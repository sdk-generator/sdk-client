<?php
declare(strict_types=1);

namespace SDKClient\Tests;

use SDKClient\Authentication\ClientCertificate;
use SDKClient\Client;
use SDKClient\Transport\CurlTransport;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;

/** Check the native transport against a loopback server and a test-only CA. */
final class RealMutualTlsTest extends TestCase
{
    private string $directory;
    /** @var resource|null */
    private $process = null;
    /** @var array<int, resource> */
    private array $pipes = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/mtls-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        foreach ($this->pipes as $pipe) {
            fclose($pipe);
        }
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    /**
     * A certificate authority: its certificate and key.
     *
     * @return array{\OpenSSLCertificate, \OpenSSLAsymmetricKey}
     */
    private function authority(string $name): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key, 'OpenSSL cannot make keys here.');
        $request = openssl_csr_new(['commonName' => $name], $key, ['digest_alg' => 'sha256']);
        self::assertNotFalse($request);
        $certificate = openssl_csr_sign($request, null, $key, 1, $this->extensions('ca'));
        self::assertNotFalse($certificate);
        return [$certificate, $key];
    }

    /** @param array{\OpenSSLCertificate, \OpenSSLAsymmetricKey} $authority @return array{string, string} PEM of the certificate and of its key */
    private function issue(string $commonName, array $authority): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        $request = openssl_csr_new(['commonName' => $commonName], $key, ['digest_alg' => 'sha256']);
        self::assertNotFalse($request);
        $options = $this->extensions($commonName === 'localhost' ? 'server' : 'client');
        $certificate = openssl_csr_sign($request, $authority[0], $authority[1], 1, $options, random_int(2, PHP_INT_MAX >> 8));
        self::assertNotFalse($certificate);
        openssl_x509_export($certificate, $certificatePem);
        openssl_pkey_export($key, $keyPem);
        return [$certificatePem, $keyPem];
    }

    /** @return array<string, string> */
    private function extensions(string $role): array
    {
        $config = $this->file('openssl.cnf', <<<'INI'
            [ca]
            basicConstraints = critical,CA:TRUE
            keyUsage = critical,keyCertSign,cRLSign
            [server]
            basicConstraints = CA:FALSE
            subjectAltName = DNS:localhost
            extendedKeyUsage = serverAuth
            [client]
            basicConstraints = CA:FALSE
            extendedKeyUsage = clientAuth
            INI);
        return ['digest_alg' => 'sha256', 'config' => $config, 'x509_extensions' => $role];
    }

    private function file(string $name, string $contents): string
    {
        $path = $this->directory . '/' . $name;
        file_put_contents($path, $contents);
        return $path;
    }

    /** @return array{string, string} The server's URL and its request log */
    private function startServer(string $serverPem, string $caPem): array
    {
        $log = $this->file('requests.log', '');
        $this->process = proc_open([PHP_BINARY, __DIR__ . '/fixtures/tls-server.php', $this->file('server.pem', $serverPem), $this->file('ca.pem', $caPem), $log], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $this->pipes);
        self::assertIsResource($this->process);
        stream_set_timeout($this->pipes[1], 15);
        $port = trim((string) fgets($this->pipes[1]));
        self::assertTrue(ctype_digit($port), 'The TLS server printed no port.');
        return ['https://localhost:' . $port, $log];
    }

    private static function client(string $url, ?ClientCertificate $certificate, string $caFile): Client
    {
        return new Client($url, transport: new CurlTransport(timeout: 5, caFile: $caFile),
            auth: $certificate === null ? [] : [$certificate]);
    }

    public function testTheCertificateIsPresentedAndAcceptedWhenTheAuthoritySignedIt(): void
    {
        $authority = $this->authority('Test CA');
        openssl_x509_export($authority[0], $caPem);
        [$serverCertificate, $serverKey] = $this->issue('localhost', $authority);
        [$clientCertificate, $clientKey] = $this->issue('the-client', $authority);
        [$url, $log] = $this->startServer($serverCertificate . $serverKey, $caPem);
        $certificate = new ClientCertificate($this->file('client.crt', $clientCertificate), $this->file('client.key', $clientKey));

        self::client($url, $certificate, $this->file('trust.pem', $caPem))->get('/ping');

        $requests = array_map(static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR), file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
        self::assertSame([['method' => 'GET', 'target' => '/ping', 'clientCn' => 'the-client']], $requests);
    }

    public function testACertificateInOneFileWithItsKeyWorksToo(): void
    {
        $authority = $this->authority('Test CA');
        openssl_x509_export($authority[0], $caPem);
        [$serverCertificate, $serverKey] = $this->issue('localhost', $authority);
        [$clientCertificate, $clientKey] = $this->issue('combined', $authority);
        [$url, $log] = $this->startServer($serverCertificate . $serverKey, $caPem);

        self::client($url, new ClientCertificate($this->file('client.pem', $clientCertificate . $clientKey)), $this->file('trust.pem', $caPem))->get('/ping');

        self::assertStringContainsString('"clientCn":"combined"', (string) file_get_contents($log));
    }

    public function testACertificateFromAnotherAuthorityIsRefusedByTheHandshake(): void
    {
        $authority = $this->authority('Test CA');
        $stranger = $this->authority('Somebody else');
        openssl_x509_export($authority[0], $caPem);
        [$serverCertificate, $serverKey] = $this->issue('localhost', $authority);
        [$clientCertificate, $clientKey] = $this->issue('impostor', $stranger);
        [$url, $log] = $this->startServer($serverCertificate . $serverKey, $caPem);
        $certificate = new ClientCertificate($this->file('client.crt', $clientCertificate), $this->file('client.key', $clientKey));
        $client = self::client($url, $certificate, $this->file('trust.pem', $caPem));

        try {
            $client->get('/ping');
            self::fail('A certificate of another authority was accepted.');
        } catch (ClientExceptionInterface) {
            self::assertSame('', trim((string) file_get_contents($log)), 'The request reached the application.');
        }
    }

    public function testWithoutACertificateTheHandshakeFails(): void
    {
        $authority = $this->authority('Test CA');
        openssl_x509_export($authority[0], $caPem);
        [$serverCertificate, $serverKey] = $this->issue('localhost', $authority);
        [$url, $log] = $this->startServer($serverCertificate . $serverKey, $caPem);
        $client = self::client($url, null, $this->file('trust.pem', $caPem));

        try {
            $client->get('/ping');
            self::fail('A client without a certificate was served.');
        } catch (ClientExceptionInterface) {
            self::assertSame('', trim((string) file_get_contents($log)));
        }
    }
}
