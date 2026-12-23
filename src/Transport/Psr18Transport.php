<?php

declare(strict_types=1);

namespace SDKClient\Transport;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\{RequestInterface, ResponseInterface};

/** An injected PSR-18 client owns its HTTP settings and buffering behavior. */
final readonly class Psr18Transport implements Transport
{
    public function __construct(private ClientInterface $client) {}

    public function send(RequestInterface $request, bool $stream = false): ResponseInterface
    {
        return $this->client->sendRequest($request);
    }
}
