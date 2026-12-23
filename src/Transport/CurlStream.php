<?php

declare(strict_types=1);

namespace SDKClient\Transport;

use CurlHandle;
use CurlMultiHandle;
use GuzzleHttp\Psr7\BufferStream;
use GuzzleHttp\Psr7\StreamDecoratorTrait;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use SDKClient\Exceptions\ClientException;

/** @internal Pull one cURL chunk at a time, pausing while the consumer reads it. */
final class CurlStream implements StreamInterface
{
    use StreamDecoratorTrait;

    private BufferStream $stream;
    private ?CurlMultiHandle $multi;
    private int $position = 0;

    public function __construct(
        private readonly CurlHandle $curl,
        private readonly RequestInterface $request,
        string &$headers,
    ) {
        $buffer = $this->stream = new BufferStream(PHP_INT_MAX);
        curl_setopt($curl, CURLOPT_WRITEFUNCTION, static fn ($handle, string $bytes): int =>
            $buffer->eof() ? $buffer->write($bytes) : CURL_WRITEFUNC_PAUSE
        );
        $this->multi = curl_multi_init();
        $status = curl_multi_add_handle($this->multi, $curl);
        if ($status !== CURLM_OK) {
            throw new ClientException($request, curl_multi_strerror($status));
        }
        $this->receive($headers);
    }

    private function receive(string &$headers = ''): void
    {
        while ($this->multi !== null) {
            $status = curl_multi_exec($this->multi, $running);
            if ($status !== CURLM_OK) {
                throw new ClientException($this->request, curl_multi_strerror($status));
            }
            if (!$running) {
                $result = curl_multi_info_read($this->multi);
                $this->release();
                if ($result && $result['result'] !== CURLE_OK) {
                    throw ClientException::fromCurl($this->request, $this->curl, $result['result']);
                }
                return;
            }

            // Return final headers even when the first body byte has not arrived yet.
            if (!$this->stream->eof()) {
                return;
            }
            if (str_ends_with($headers, "\r\n\r\n") && curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE) >= 200) {
                return;
            }
            if (curl_multi_select($this->multi) === -1) {
                usleep(1000);
            }
        }
    }

    public function read($length): string
    {
        if ($length < 0) {
            throw new \InvalidArgumentException('Read length cannot be negative.');
        }
        if ($length && $this->multi !== null && $this->stream->eof()) {
            $code = curl_pause($this->curl, CURLPAUSE_CONT);
            if ($code !== CURLE_OK) {
                throw ClientException::fromCurl($this->request, $this->curl, $code);
            }
            $this->receive();
        }
        $bytes = $this->stream->read($length);
        $this->position += strlen($bytes);
        return $bytes;
    }

    public function eof(): bool
    {
        return $this->multi === null && $this->stream->eof();
    }

    public function getMetadata($key = null): mixed
    {
        $metadata = ['unread_bytes' => $this->stream->getSize()];
        return $key === null ? $metadata : ($metadata[$key] ?? null);
    }

    /** @return array{position: int} */
    public function __debugInfo(): array
    {
        return ['position' => $this->tell()];
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function getSize(): ?int
    {
        return $this->eof() ? $this->position : null;
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write($string): int
    {
        throw new \RuntimeException('A response stream is read-only.');
    }

    private function release(): void
    {
        if ($this->multi !== null) {
            curl_multi_remove_handle($this->multi, $this->curl);
            $this->multi = null;
        }
    }

    public function close(): void
    {
        $this->release();
        $this->stream->close();
    }

    public function detach()
    {
        $this->close();
        return null;
    }
}
