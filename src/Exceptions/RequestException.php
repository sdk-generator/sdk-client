<?php

declare(strict_types=1);

namespace SDKClient\Exceptions;

use Psr\Http\Client\RequestExceptionInterface;

final class RequestException extends ClientException implements RequestExceptionInterface
{
}
