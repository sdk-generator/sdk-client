<?php

declare(strict_types=1);

namespace SDKClient\Transport;

use InvalidArgumentException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SDKClient\Authentication\{Authentication, Credentials};
use SDKClient\Hooks;

/** @internal Executes a prepared SDK request. Raw PSR-18 messages bypass this layer. */
final readonly class Exchange
{
    public function __construct(
        private Transport $transport,
        private int $retries,
        private ?Hooks $hooks,
    ) {
        if ($retries < 0) {
            throw new InvalidArgumentException('Retries cannot be negative.');
        }
    }

    /** @param list<Authentication> $auth */
    public function send(RequestInterface $request, bool $stream, array $auth): ResponseInterface
    {
        if (!$auth && !$this->hooks && !$this->retries) {
            return $this->transport->send($request, $stream);
        }

        for ($attempt = 1; ; ++$attempt) {
            $this->hooks?->beforeSend?->__invoke($request->getMethod(), $attempt);
            try {
                $credentials = $auth ? new Credentials($request, $auth) : null;
                $response = $this->transport instanceof CurlTransport
                    ? $this->transport->send($request, $stream, $credentials)
                    : $this->transport->send($credentials?->signedRequest() ?? $request, $stream);

                $status = $response->getStatusCode();
                $rejected = $status === 401 && $credentials?->rejected($response);
            } catch (\Throwable $error) {
                $this->hooks?->onError?->__invoke($error::class, $attempt);
                throw $error;
            }

            $this->hooks?->afterResponse?->__invoke($status, $attempt);
            if ($attempt > $this->retries) {
                return $response;
            }

            $delay = Retry::delay($request, $response, $rejected && $attempt === 1);
            if ($delay === null) {
                return $response;
            }

            $response->getBody()->close();
            $this->hooks?->onRetry?->__invoke($status, $attempt + 1, $delay);
            if ($delay > 0) {
                sleep($delay);
            }
        }
    }
}
