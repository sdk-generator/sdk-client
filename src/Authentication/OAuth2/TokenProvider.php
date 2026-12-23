<?php

declare(strict_types=1);

namespace SDKClient\Authentication\OAuth2;

interface TokenProvider
{
    /** Return a valid token, obtaining or renewing it when needed. */
    public function accessToken(): string;

    /** Discard only the rejected token, or the current token when called without arguments. */
    public function invalidate(#[\SensitiveParameter] ?string $rejected = null): bool;
}
