<?php

declare(strict_types=1);

namespace SDKClient\Transport;

use CurlHandle;
use GuzzleHttp\Psr7\Message;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SDKClient\Authentication\Credentials;
use SDKClient\Exceptions\ClientException;
use SDKClient\Exceptions\RequestException;
use SDKClient\Methods;

final class CurlTransport implements Transport
{
    private ?CurlHandle $connection = null;

    public function __construct(
        private readonly float $timeout = 30,
        private readonly float $connect_timeout = 10,
        private readonly ?string $caFile = null,
    ) {
        if ($timeout < 0 || $connect_timeout < 0 || !is_finite($timeout) || !is_finite($connect_timeout)) {
            throw new \InvalidArgumentException('Timeouts must be finite and non-negative.');
        }
    }

    public function send(
        RequestInterface $request,
        bool $stream = false,
        #[\SensitiveParameter] ?Credentials $credentials = null,
    ): ResponseInterface {
        $uri = $credentials->uri ?? $request->getUri();
        if (!in_array($uri->getScheme(), ['http', 'https'], true) || $uri->getHost() === '' || $uri->getUserInfo() !== '') {
            throw new RequestException($request, 'Expected an absolute HTTP(S) URL without user information.');
        }

        // A live response owns its handle. Completed requests reuse the connection.
        // Do not share a TLS session authenticated with a per-operation certificate.
        $curl = $stream || isset($credentials->certificate) ? self::handle() : ($this->connection ??= self::handle());
        $head = '';
        try {
            $options = [
                CURLOPT_URL => (string) $uri,
                CURLOPT_CUSTOMREQUEST => $request->getMethod(),
                CURLOPT_NOBODY => $request->getMethod() === Methods::HEAD->value,
                CURLOPT_PATH_AS_IS => true,
                CURLOPT_SUPPRESS_CONNECT_HEADERS => true,
                CURLOPT_CONNECTTIMEOUT_MS => (int) ceil($this->connect_timeout * 1000),
                CURLOPT_TIMEOUT_MS => (int) ceil($this->timeout * 1000),
                CURLOPT_ENCODING => $request->getHeaderLine('Accept-Encoding') ?: ($stream ? 'identity' : 'gzip, deflate'),
                CURLOPT_HTTPHEADER => self::headers($request, $credentials),
                CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$head): int {
                    if (str_starts_with($line, 'HTTP/')) {
                        $head = $line;
                    } elseif (!str_ends_with($head, "\r\n\r\n")) {
                        $head .= $line;
                    }
                    return strlen($line);
                },
            ];

            if ($this->caFile !== null) {
                $options[CURLOPT_CAINFO] = $this->caFile;
            }
            if (isset($credentials->certificate)) {
                $options += $credentials->certificate->options();
            }
            if (isset($credentials->bearer)) {
                $options[CURLOPT_HTTPAUTH] = CURLAUTH_BEARER;
                $options[CURLOPT_XOAUTH2_BEARER] = $credentials->bearer;
            } elseif (isset($credentials->basic)) {
                $options[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;
                $options[CURLOPT_USERPWD] = $credentials->basic;
            }

            if (!curl_setopt_array($curl, $options + self::upload($request))) {
                throw new RequestException($request, 'Cannot configure the HTTP request.');
            }
            if ($stream) {
                $body = new CurlStream($curl, $request, $head);
            } else {
                $file = Utils::tryFopen('php://temp/maxmemory:1048576', 'w+b');
                curl_setopt($curl, CURLOPT_FILE, $file);
                if (!curl_exec($curl)) {
                    throw ClientException::fromCurl($request, $curl, curl_errno($curl));
                }
                rewind($file);
                $body = Utils::streamFor($file);
            }

            $response = Message::parseResponse($head)->withBody($body)->withoutHeader('Transfer-Encoding');
            if ($response->hasHeader('Content-Encoding') && $request->getMethod() !== Methods::HEAD->value && $response->getStatusCode() !== 304) {
                $response = $response->withoutHeader('Content-Encoding')->withoutHeader('Content-Length');
            }
            return $response;
        } catch (ClientException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new ClientException($request, $e->getMessage(), previous: $e);
        } finally {
            if (!$stream) {
                curl_reset($curl);
            }
        }
    }

    private static function handle(): CurlHandle
    {
        return curl_init() ?: throw new \RuntimeException('Cannot initialize cURL.');
    }

    /** @return array<int, mixed> */
    private static function upload(RequestInterface $request): array
    {
        try {
            $body = $request->getBody();
            $size = $body->getSize();
            if ($size === 0 && !in_array($request->getMethod(), [Methods::POST->value, Methods::PUT->value, Methods::PATCH->value], true)) {
                return [];
            }
            if ($request->getMethod() === Methods::HEAD->value) {
                throw new \InvalidArgumentException('HEAD cannot send a body.');
            }
            if ($body->isSeekable() && $body->tell() !== 0) {
                $body->rewind();
            }
        } catch (\Throwable $e) {
            throw new RequestException($request, $e->getMessage(), previous: $e);
        }

        return [
            CURLOPT_UPLOAD => true,
            CURLOPT_INFILESIZE => $size ?? -1,
            CURLOPT_READFUNCTION => static function ($handle, $file, int $length) use ($body, $request): string {
                try {
                    return $body->read($length);
                } catch (\Throwable $e) {
                    throw new RequestException($request, $e->getMessage(), previous: $e);
                }
            },
        ];
    }

    /** @return list<string> */
    private static function headers(RequestInterface $request, #[\SensitiveParameter] ?Credentials $credentials): array
    {
        $lines = [];
        foreach ($request->getHeaders() as $name => $values) {
            // Let cURL frame the body and negotiate compression.
            $key = strtolower($name);
            if (in_array($key, ['content-length', 'transfer-encoding', 'accept-encoding'], true)
                || isset($credentials->headers[$key])
                || ($key === 'authorization' && (isset($credentials->basic) || isset($credentials->bearer)))) {
                continue;
            }
            foreach ($values as $value) {
                $lines[] = $value === '' ? "$name;" : "$name: $value";
            }
        }
        foreach ($credentials->headers ?? [] as $name => $value) {
            $lines[] = "$name: $value";
        }
        if (!isset($credentials->headers['expect']) && !$request->hasHeader('Expect')) {
            $lines[] = 'Expect:';
        }
        return $lines;
    }
}
