<?php

declare(strict_types=1);

namespace SDKClient;

use Closure;

/** Optional observations. Attempts start at one. */
final readonly class Hooks
{
    /**
     * @param (Closure(string, int): void)|null $beforeSend Method and attempt.
     * @param (Closure(int, int): void)|null $afterResponse Status and attempt.
     * @param (Closure(int, int, int): void)|null $onRetry Status (0 on network failure), next attempt and seconds to wait.
     * @param (Closure(class-string, int): void)|null $onError Exception class and attempt.
     * @param (Closure(int, int, string): void)|null $onRedirect Status, next attempt and next method.
     */
    public function __construct(
        public ?Closure $beforeSend = null,
        public ?Closure $afterResponse = null,
        public ?Closure $onRetry = null,
        public ?Closure $onError = null,
        public ?Closure $onRedirect = null,
    ) {}
}
