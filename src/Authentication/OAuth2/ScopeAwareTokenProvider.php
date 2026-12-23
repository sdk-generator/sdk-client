<?php

declare(strict_types=1);

namespace SDKClient\Authentication\OAuth2;

interface ScopeAwareTokenProvider extends TokenProvider
{
    /** @return list<string>|null Scopes of the token returned by accessToken(), or null when unknown. */
    public function grantedScopes(): ?array;
}
