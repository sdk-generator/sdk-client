<?php

declare(strict_types=1);

namespace SDKClient\Exceptions;

use Psr\Http\Client\NetworkExceptionInterface;

final class NetworkException extends ClientException implements NetworkExceptionInterface
{
}
