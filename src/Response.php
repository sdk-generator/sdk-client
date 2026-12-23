<?php

declare(strict_types=1);

namespace SDKClient;

use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

final readonly class Response
{
    public bool $allowsBody;

    public function __construct(public ResponseInterface $http, ?string $method = null)
    {
        $status = $http->getStatusCode();
        $this->allowsBody = $status >= 200 && $method !== Methods::HEAD->value
            && ($method !== Methods::CONNECT->value || $status >= 300)
            && !in_array($status, [204, 205, 304], true);
    }

    /** @return array{status: int} */
    public function __debugInfo(): array
    {
        return ['status' => $this->status()];
    }

    public function status(): int
    {
        return $this->http->getStatusCode();
    }

    public function getBody(): StreamInterface
    {
        return $this->http->getBody();
    }

    /** Decode from the current stream position, without retaining an extra copy. */
    public function data(): mixed
    {
        if (!$this->allowsBody) {
            return null;
        }

        $serializer = ContentType::resolve($this->http->getHeaderLine('Content-Type'));
        return $serializer::deserialize($this->getBody());
    }

    /** Copy the remaining bytes without decoding them or replacing an existing file. */
    public function save(string $path): void
    {
        $source = $this->getBody();
        $start = $source->tell();
        $target = Utils::streamFor(Utils::tryFopen($path, 'xb'));
        $complete = false;
        try {
            Utils::copyToStream($source, $target);
            $complete = $source->eof() && $target->tell() === $source->tell() - $start;
            if (!$complete) {
                throw new RuntimeException('The download did not write the entire response.');
            }
        } finally {
            $target->close();
            if (!$complete) {
                unlink($path);
            }
        }
    }
}
