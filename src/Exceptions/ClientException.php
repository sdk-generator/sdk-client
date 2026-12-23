<?php

declare(strict_types=1);

namespace SDKClient\Exceptions;

use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\RequestInterface;

class ClientException extends \RuntimeException implements ClientExceptionInterface
{
    use ExceptionContext;

    public function __construct(
        private readonly RequestInterface $request,
        string $message,
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    final public function getRequest(): RequestInterface
    {
        return $this->request;
    }

    public static function fromCurl(RequestInterface $request, \CurlHandle $curl, int $code): self
    {
        // The per-transfer cURL message can include a URL containing query credentials.
        $message = curl_strerror($code);
        return match ($code) {
            CURLE_URL_MALFORMAT, CURLE_READ_ERROR, CURLE_UNSUPPORTED_PROTOCOL
                => new RequestException($request, $message, $code),
            CURLE_WRITE_ERROR => new self($request, $message, $code),
            default => new NetworkException($request, $message, $code),
        };
    }
}
