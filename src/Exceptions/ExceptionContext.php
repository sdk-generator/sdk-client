<?php

declare(strict_types=1);

namespace SDKClient\Exceptions;

/** @internal Keep arbitrary messages, request data, traces and nested exceptions out of diagnostics. */
trait ExceptionContext
{
    /** @return array{type: class-string, code: int} */
    public function logContext(): array
    {
        return ['type' => static::class, 'code' => $this->getCode()];
    }

    /** @return array{type: class-string, code: int} */
    public function __debugInfo(): array
    {
        return $this->logContext();
    }
}
