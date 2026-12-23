<?php

declare(strict_types=1);

namespace SDKClient\Tests;

use GuzzleHttp\Psr7\{NoSeekStream, Request, Response, UploadedFile, Utils};
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use SDKClient\Authentication\{Bearer, ClientCertificate, Security};
use SDKClient\{Client, ContentType, Hooks};
use SDKClient\Exceptions\NetworkException;
use SDKClient\Transport\{Psr18Transport, Redirects, Retry, Transport};

final class ReplayTest extends TestCase
{
    private const string BASE = 'https://api.example.test/';

    public function testNetworkFailureAndHttpStatusShareOneBudget(): void
    {
        $transport = $this->createMock(Transport::class);
        $calls = 0;
        $transport->expects(self::exactly(3))->method('send')->willReturnCallback(
            static function (RequestInterface $r) use (&$calls): Response {
                ++$calls;
                if ($calls === 1) {
                    throw new NetworkException($r, 'offline');
                }
                return new Response(503, ['Retry-After' => '0']);
            }
        );
        $events = [];
        $log = static function (...$event) use (&$events): void { $events[] = $event; };
        $api = new Client(self::BASE, transport: $transport,
            middleware: [new Retry(attempts: 3, networkErrors: true)], hooks: new Hooks(onError: $log, onRetry: $log));
        self::assertSame(503, $api->get('/')->status());
        self::assertSame([[NetworkException::class, 1], [0, 2, 0], [503, 3, 0]], $events);
    }

    #[TestWith(['GET', false])]
    #[TestWith(['POST', true])]
    #[TestWith(['PUT', true])]
    public function testNeverReplaysAnUnsafeRequestAfterNetworkFailure(string $method, bool $enabled): void
    {
        $failure = new NetworkException(new Request($method, self::BASE), 'offline');
        $transport = $this->createMock(Transport::class);
        $transport->expects(self::once())->method('send')->willThrowException($failure);
        $retry = new Retry(methods: ['GET', 'PUT'], networkErrors: $enabled, replayBody: true);
        $api = new Client(self::BASE, transport: $transport, middleware: [$retry]);
        $stream = $method === 'PUT' ? new NoSeekStream(Utils::streamFor('bytes')) : null;
        $this->expectException(NetworkException::class);
        $api->request($method, '/', body: $stream, content_type: ContentType::BINARY);
    }

    public function testNamedAuthorizationDoesNotReturnAfterCrossOriginRedirect(): void
    {
        $transport = $this->createMock(Transport::class);
        $transport->expects(self::exactly(2))->method('send')->willReturnCallback(
            static function (RequestInterface $r): Response {
                if ($r->getUri()->getHost() === 'cdn.example.test') {
                    self::assertFalse($r->hasHeader('Authorization'));
                    return new Response(200);
                }
                self::assertSame('Bearer managed', $r->getHeaderLine('Authorization'));
                return new Response(302, ['Location' => 'https://cdn.example.test/download']);
            },
        );
        $client = new Client(self::BASE, headers: ['Authorization' => 'default'], transport: $transport,
            middleware: [new Redirects()], allowed_origins: ['https://cdn.example.test'],
            security: new Security(['private' => new Bearer('managed')]));
        self::assertSame(200, $client->request('GET', '/', requirements: [['private' => []]])->status());
    }

    public function testPsr18TransportAndRawMessagesKeepTheirOwnIdentity(): void
    {
        $psr = $this->createMock(ClientInterface::class);
        $request = new Request('GET', self::BASE);
        $response = new Response(200);
        $psr->expects(self::once())->method('sendRequest')->with(self::identicalTo($request))->willReturn($response);
        $client = new Client(self::BASE, transport: new Psr18Transport($psr), auth: [new Bearer('private')]);
        self::assertSame($response, $client->sendRequest($request));
    }

    public function testCertificateIsNeverSignedIntoAnHttpMessage(): void
    {
        $transport = $this->createMock(Transport::class);
        $transport->expects(self::never())->method('send');
        $certificate = new ClientCertificate('local.pem', password: 'example-passphrase');
        self::assertStringNotContainsString('example-passphrase', print_r($certificate, true));
        $this->expectException(\InvalidArgumentException::class);
        (new Client('http://127.0.0.1/', transport: $transport, auth: [$certificate]))->get('/');
    }

    public function testPreEncodedJsonNullAndAbsentBodyAreDifferent(): void
    {
        $stream = Utils::streamFor('null');
        $http = $this->createMock(Transport::class);
        $http->expects(self::exactly(2))->method('send')->willReturnCallback(
            static function (RequestInterface $request) use ($stream): Response {
                if ($request->getUri()->getPath() === '/null') {
                    self::assertSame($stream, $request->getBody());
                    self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
                } else {
                    self::assertSame(0, $request->getBody()->getSize());
                    self::assertFalse($request->hasHeader('Content-Type'));
                }
                return new Response(204);
            }
        );
        $client = new Client(self::BASE, transport: $http);
        $client->post('/null', $stream, ContentType::JSON);
        $client->post('/empty');
    }

    public function testUploadListRewindsAndRetainsRepeatedNames(): void
    {
        $stream = Utils::streamFor('one');
        $stream->read(2);
        $file = new UploadedFile($stream, 3, UPLOAD_ERR_OK, 'one.txt', 'text/plain');
        $other = new UploadedFile(Utils::streamFor('two'), 3, UPLOAD_ERR_OK, 'two.txt', 'text/plain');
        [, $body] = ContentType::encode(ContentType::MULTIPART, ['files' => [$file, $other]]);
        self::assertSame(2, substr_count((string) $body, 'name="files"'));
        self::assertStringContainsString("\r\none\r\n", (string) $body);
        self::assertStringContainsString('filename="two.txt"', (string) $body);
        $this->expectException(\UnexpectedValueException::class);
        ContentType::encode(ContentType::MULTIPART, ['files' => [$file, $file]]);
    }

    #[TestWith(["line\nbreak", UPLOAD_ERR_OK])]
    #[TestWith(['"bad"', UPLOAD_ERR_OK])]
    #[TestWith(['bad.txt', UPLOAD_ERR_PARTIAL])]
    public function testMalformedOrFailedUploadIsNotSent(string $name, int $error): void
    {
        $file = new UploadedFile(Utils::streamFor('abc'), 3, $error, $name, 'text/plain');
        $this->expectException(\UnexpectedValueException::class);
        ContentType::encode(ContentType::MULTIPART, ['document' => $file]);
    }

    public function testMultipartJsonUsesItsOwnSerializer(): void
    {
        [, $body] = ContentType::encode(ContentType::MULTIPART, [
            ['name' => 'data', 'headers' => ['Content-Type' => 'application/json'], 'contents' => (object) ['id' => 1]],
        ]);
        self::assertStringContainsString('{"id":1}', (string) $body);
    }
}
