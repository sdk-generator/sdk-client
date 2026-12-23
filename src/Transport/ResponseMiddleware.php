<?php

declare(strict_types=1);

namespace SDKClient\Transport;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

interface ResponseMiddleware
{
    /**
     * Return a follow-up request, a retry delay in seconds, or null to pass.
     * $attempt starts at 1 and counts only this middleware's attempts.
     * Limit replays by attempt and method. Return null once the limit is reached.
     * The request has no credentials added by the authentication provider.
     */
    public function after(
        RequestInterface $request,
        ResponseInterface $response,
        int $attempt,
        bool $tokenRejected,
    ): RequestInterface|int|null;
}
