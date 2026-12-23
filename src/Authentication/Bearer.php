<?php

declare(strict_types=1);

namespace SDKClient\Authentication;

use GuzzleHttp\Psr7\Header;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use SDKClient\Authentication\OAuth2\TokenProvider;
use SensitiveParameter;
use SensitiveParameterValue;

final readonly class Bearer implements Authentication
{
    private SensitiveParameterValue $credential;

    public function __construct(#[SensitiveParameter] string|TokenProvider $token)
    {
        $this->credential = new SensitiveParameterValue(is_string($token) ? self::token($token) : $token);
    }

    public function apply(#[SensitiveParameter] Credentials $credentials): void
    {
        $value = $this->credential->getValue();
        if ($value instanceof TokenProvider) {
            $credentials->bearer(self::token($value->accessToken(), $value), $value);
        } else {
            $credentials->bearer($value);
        }
    }

    /** @internal A comma can separate parameters or start a different challenge. */
    public static function invalidToken(ResponseInterface $response): bool
    {
        foreach ($response->getHeader('WWW-Authenticate') as $line) {
            $bearer = false;
            foreach (Header::splitList($line) as $part) {
                if (!preg_match('/^[^\s=]+\s*=/', $part)) {
                    $challenge = preg_split('/[ \t]+/', $part, 2);
                    $bearer = strcasecmp($challenge[0], 'Bearer') === 0;
                    $part = $challenge[1] ?? '';
                }
                if ($bearer && preg_match('/^(?i:error)\s*=\s*(?:"invalid_token"|invalid_token)$/D', $part)) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function token(#[SensitiveParameter] string $token, ?TokenProvider $provider = null): string
    {
        if (!preg_match('/^[a-zA-Z0-9._~+\/-]+=*$/D', $token)) {
            $provider?->invalidate($token);
            throw new InvalidArgumentException('Invalid Bearer token.');
        }

        return $token;
    }
}
