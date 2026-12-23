<?php

declare(strict_types=1);

namespace SDKClient\Exceptions;

final class OAuth2Exception extends \RuntimeException
{
    use ExceptionContext;
}
