<?php

declare(strict_types=1);

namespace SDKClient\Authentication\OAuth2;

use Closure;
use GuzzleHttp\Psr7\Uri;
use InvalidArgumentException;
use SDKClient\Authentication\Basic;
use SDKClient\Client;
use SDKClient\ContentType;
use SDKClient\Exceptions\OAuth2Exception;
use SDKClient\Transport\Transport;
use SensitiveParameter;
use SensitiveParameterValue;

/** OAuth 2.0 client credentials grant (RFC 6749, section 4.4). */
final class ClientCredentials implements ScopeAwareTokenProvider
{
    private readonly Client $endpoint;
    private readonly SensitiveParameterValue $form;
    private readonly Closure $clock;
    private ?SensitiveParameterValue $token = null;
    private int $renewAt = 0;
    /** @var list<string>|null */
    private ?array $granted = null;

    /**
     * @param list<string> $scopes
     * @param (Closure(): int)|null $clock Current time in seconds.
     * @param (Closure(?int): void)|null $onTokenAcquired Lifetime in seconds if supplied.
     * @param (Closure(): void)|null $onInvalidate
     * @param int|null $renewBefore Seconds before expiry, or null for the adaptive margin.
     */
    public function __construct(
        string $tokenUrl,
        #[SensitiveParameter] string $clientId,
        #[SensitiveParameter] string $clientSecret,
        private readonly array $scopes = [],
        bool $secretInBody = false,
        ?Transport $transport = null,
        ?Closure $clock = null,
        private readonly ?Closure $onTokenAcquired = null,
        private readonly ?Closure $onInvalidate = null,
        private readonly ?int $renewBefore = null,
    ) {
        if ($renewBefore !== null && $renewBefore < 0) {
            throw new InvalidArgumentException('The token renewal margin cannot be negative.');
        }
        $url = new Uri($tokenUrl);
        if ($url->getUserInfo() !== '' || str_contains($tokenUrl, '#')
            || ($url->getScheme() !== 'https' && !in_array($url->getHost(), ['localhost', '127.0.0.1', '[::1]'], true))) {
            throw new InvalidArgumentException('Use an HTTPS token URL without user info or fragment. HTTP is allowed on loopback.');
        }
        if ($clientId === '' || $clientSecret === '') {
            throw new InvalidArgumentException('OAuth2 requires a client ID and secret.');
        }

        $form = ['grant_type' => 'client_credentials'];
        if ($scopes) {
            foreach ($scopes as $scope) {
                // A scope is one printable ASCII token, excluding quotes and backslashes.
                if (!preg_match('/^[\x21\x23-\x5B\x5D-\x7E]+$/D', $scope)) {
                    throw new InvalidArgumentException('Invalid OAuth2 scope.');
                }
            }
            $form['scope'] = implode(' ', $scopes);
        }

        $auth = [];
        if ($secretInBody) {
            $form['client_id'] = $clientId;
            $form['client_secret'] = $clientSecret;
        } else {
            // RFC 6749 section 2.3.1 applies form encoding before HTTP Basic.
            $auth[] = new Basic(urlencode($clientId), urlencode($clientSecret));
        }

        $this->form = new SensitiveParameterValue($form);
        $this->clock = $clock ?? time(...);
        $this->endpoint = new Client(
            base_uri: $url,
            content_type: ContentType::FORM,
            headers: ['Accept' => ContentType::JSON],
            transport: $transport,
            auth: $auth,
        );
    }

    /** @return array{tokenCached: bool} */
    public function __debugInfo(): array
    {
        return ['tokenCached' => $this->token !== null];
    }

    public function accessToken(): string
    {
        $now = ($this->clock)();
        if ($this->token !== null && $now < $this->renewAt) {
            return $this->token->getValue();
        }

        $this->token = null;
        $this->granted = null;
        $response = $this->endpoint->post('', $this->form->getValue());
        $status = $response->status();
        if ($status !== 200) {
            throw new OAuth2Exception("OAuth2 token request failed with HTTP $status.", $status);
        }

        try {
            $data = $response->data();
        } catch (\JsonException $error) {
            throw new OAuth2Exception('Invalid OAuth2 JSON response.', previous: $error);
        }

        $token = $data->access_token ?? null;
        $type = $data->token_type ?? null;
        if (!is_string($token) || $token === '' || !is_string($type) || strcasecmp($type, 'Bearer') !== 0) {
            throw new OAuth2Exception('Expected an OAuth2 Bearer access token.');
        }
        $granted = $this->scopes ?: null;
        if (isset($data->scope)) {
            if (!is_string($data->scope)) {
                throw new OAuth2Exception('Invalid OAuth2 scope list.');
            }
            $granted = $data->scope === '' ? [] : explode(' ', $data->scope);
            if (array_diff($this->scopes, $granted)) {
                throw new OAuth2Exception('OAuth2 did not grant the requested scopes.');
            }
        }

        // Without a lifetime the token can only be used for this call.
        if (isset($data->expires_in)) {
            $ttl = $data->expires_in;
            if (is_string($ttl) && preg_match('/^[0-9]+$/D', $ttl)) {
                $ttl = (int) $ttl;
            }
            if (!is_int($ttl) || $ttl <= 0 || $ttl > PHP_INT_MAX - $now || $now + $ttl <= ($this->clock)()) {
                throw new OAuth2Exception('Invalid or expired OAuth2 token lifetime.');
            }

            $margin = $this->renewBefore ?? min(30, intdiv($ttl, 10));
            $this->renewAt = $now + $ttl - min($ttl, $margin);
            $this->token = new SensitiveParameterValue($token);
        }

        $this->granted = $granted;
        $this->onTokenAcquired?->__invoke($ttl ?? null);
        return $token;
    }

    public function grantedScopes(): ?array
    {
        return $this->granted;
    }

    public function invalidate(#[SensitiveParameter] ?string $rejected = null): bool
    {
        if ($this->token === null || ($rejected !== null && $this->token->getValue() !== $rejected)) {
            return false;
        }

        $this->token = null;
        $this->granted = null;
        $this->onInvalidate?->__invoke();
        return true;
    }
}
