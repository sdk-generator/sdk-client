<?php

declare(strict_types=1);

namespace SDKClient\Authentication;

use GuzzleHttp\Psr7\Uri;
use InvalidArgumentException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use SDKClient\Authentication\OAuth2\{ScopeAwareTokenProvider, TokenProvider};
use SDKClient\CookieHeader;
use SensitiveParameter;

/** @internal Resolved once per authenticated attempt, never shared between requests. */
final class Credentials implements \JsonSerializable
{
    /** @var array<string, string> */
    public private(set) array $headers = [];
    public private(set) ?UriInterface $uri = null;
    public private(set) ?string $basic = null;
    public private(set) ?string $bearer = null;
    public private(set) ?ClientCertificate $certificate = null;
    private ?TokenProvider $provider = null;

    /** @param array<array-key, Authentication> $auth */
    public function __construct(private readonly RequestInterface $request, array $auth)
    {
        $this->add($auth);
    }

    /** @param array<array-key, Authentication> $auth */
    public function add(array $auth): void
    {
        foreach ($auth as $credential) {
            // Only built-ins may populate the same attempt. Providers receive no other credentials.
            if (!$credential instanceof Basic && !$credential instanceof Bearer
                && !$credential instanceof ApiKey && !$credential instanceof ClientCertificate) {
                throw new InvalidArgumentException('Use Basic, Bearer, ApiKey or ClientCertificate in auth.');
            }
            $credential->apply($this);
        }
    }

    /** @return array{} */
    public function __debugInfo(): array
    {
        return [];
    }

    /** @return array{} */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }

    public function certificate(#[SensitiveParameter] ClientCertificate $certificate): void
    {
        if ($this->request->getUri()->getScheme() !== 'https') {
            throw new InvalidArgumentException('Client certificates require HTTPS.');
        }
        if ($this->certificate !== null) {
            throw new InvalidArgumentException('Use one client certificate per request.');
        }
        $this->certificate = $certificate;
    }

    public function basic(#[SensitiveParameter] string $credentials): void
    {
        $this->requireFreeAuthorization();
        $this->basic = $credentials;
    }

    public function bearer(#[SensitiveParameter] string $token, ?TokenProvider $provider = null): void
    {
        $this->requireFreeAuthorization();
        $this->bearer = $token;
        $this->provider = $provider;
    }

    private function requireFreeAuthorization(): void
    {
        if (isset($this->basic) || isset($this->bearer) || isset($this->headers['authorization'])) {
            throw new InvalidArgumentException('Use one Authorization scheme per request.');
        }
    }

    public function header(string $name, #[SensitiveParameter] string $value): void
    {
        $name = strtolower($name);
        if ($name === 'authorization') {
            $this->requireFreeAuthorization();
        }
        $this->headers[$name] = $value;
    }

    public function query(string $name, #[SensitiveParameter] string $key): void
    {
        $this->uri = Uri::withQueryValue($this->uri ?? $this->request->getUri(), $name, $key);
    }

    public function cookie(string $name, #[SensitiveParameter] string $key): void
    {
        $existing = $this->headers['cookie'] ?? implode('; ', $this->request->getHeader('Cookie'));
        $this->headers['cookie'] = CookieHeader::merge($existing, "$name=$key");
    }

    /** @param list<string> $scopes */
    public function allows(array $scopes): bool
    {
        if (!$scopes || !$this->provider instanceof ScopeAwareTokenProvider) {
            return true;
        }
        $granted = $this->provider->grantedScopes();
        return $granted === null || !array_diff($scopes, $granted);
    }

    public function rejected(ResponseInterface $response): bool
    {
        if (!$this->provider || !Bearer::invalidToken($response)) {
            return false;
        }

        // A one-use token may already be gone, or a concurrent grant may have replaced it.
        $this->provider->invalidate($this->bearer);
        return true;
    }

    /** Explicitly injected transports only understand complete PSR-7 requests. */
    public function signedRequest(): RequestInterface
    {
        if ($this->certificate !== null) {
            throw new InvalidArgumentException('Client certificates require the native cURL transport.');
        }
        $request = $this->uri ? $this->request->withUri($this->uri, true) : $this->request;
        foreach ($this->headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        if ($this->bearer !== null) {
            return $request->withHeader('Authorization', 'Bearer ' . $this->bearer);
        }
        if ($this->basic !== null) {
            return $request->withHeader('Authorization', 'Basic ' . base64_encode($this->basic));
        }
        return $request;
    }
}
