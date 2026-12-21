<?php

declare(strict_types=1);

namespace SDKClient\Transport;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

interface Transport
{
    public function send(RequestInterface $request, bool $stream = false): ResponseInterface;
}
