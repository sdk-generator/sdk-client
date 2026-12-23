<?php

declare(strict_types=1);

namespace SDKClient\Tests;

use GuzzleHttp\Psr7\{Request, Response};
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SDKClient\Authentication\{ApiKey, Basic, Bearer, Security};
use SDKClient\Authentication\OAuth2\{ClientCredentials, ScopeAwareTokenProvider, TokenProvider};
use SDKClient\Transport\Transport;

final class SecurityTest extends TestCase
{
    private Request $request;

    protected function setUp(): void
    {
        $this->request = new Request('GET', 'https://api.example.test/project/categories');
    }

    public function testSelectsTheFirstCompleteAlternativeWithoutLookingUpUnusableTokens(): void
    {
        $provider = $this->createMock(TokenProvider::class);
        $provider->expects(self::never())->method('accessToken');
        $security = new Security([
            'oauth' => new Bearer($provider),
            'basic' => new Basic('user', 'secret'),
            'id' => ApiKey::header('X-ID', 'account'),
            'key' => ApiKey::query('key', 'abc'),
        ]);
        $credentials = $security->credentials($this->request, [
            ['oauth' => [], 'missing' => []],
            ['id' => [], 'key' => []],
            ['basic' => []],
        ]);
        $signed = $credentials->signedRequest();
        self::assertSame('key=abc', $signed->getUri()->getQuery());
        self::assertSame(['account'], $signed->getHeader('X-ID'));
        self::assertFalse($signed->hasHeader('Authorization'));
        self::assertFalse($this->request->hasHeader('X-ID'));
        self::assertSame('[]', json_encode($credentials));
        self::assertStringNotContainsString('secret', print_r($security, true));
    }

    public function testPublicAndOptionalSecurityAreAnonymousButMissingRequiredCredentialsFail(): void
    {
        $security = new Security();
        self::assertNull($security->credentials($this->request, []));
        self::assertNull($security->credentials($this->request, [['key' => []], []]));
        $this->expectException(InvalidArgumentException::class);
        $security->credentials($this->request, [['key' => []]]);
    }

    public function testScopeAlternativesReuseTheSameTokenOnlyWithinOneAttempt(): void
    {
        $server = $this->createMock(Transport::class);
        $server->expects(self::exactly(2))->method('send')->willReturn(
            new Response(200, ['Content-Type' => 'application/json'],
                '{"token_type":"Bearer","access_token":"one","scope":"view_categories:shop"}'),
            new Response(200, ['Content-Type' => 'application/json'],
                '{"token_type":"Bearer","access_token":"two","scope":"view_categories:other"}'),
        );
        $provider = new ClientCredentials('https://auth.example.test/token', 'app', 'secret', transport: $server);
        self::assertNull($provider->grantedScopes());
        $security = new Security(['oauth' => new Bearer($provider), 'key' => ApiKey::header('X-Key', 'abc')]);
        $requirements = [
            ['oauth' => ['view_products:shop']],
            ['oauth' => ['view_categories:shop'], 'key' => []],
        ];
        $signed = $security->credentials($this->request, $requirements)->signedRequest();
        self::assertSame(['Bearer one'], $signed->getHeader('Authorization'));
        self::assertSame(['abc'], $signed->getHeader('X-Key'));
        self::assertSame(['view_categories:shop'], $provider->grantedScopes());
        $this->expectException(InvalidArgumentException::class);
        $security->credentials($this->request, $requirements);
    }

    public function testOmittedResponseScopeFallsBackToTheRequestedScopesUntilInvalidated(): void
    {
        $server = $this->createStub(Transport::class);
        $server->method('send')->willReturn(new Response(200, ['Content-Type' => 'application/json'],
            '{"token_type":"Bearer","access_token":"one","expires_in":60}'));
        $provider = new ClientCredentials('https://auth.example.test/token', 'app', 'secret', ['read'], transport: $server);
        $provider->accessToken();
        self::assertSame(['read'], $provider->grantedScopes());
        self::assertFalse($provider->invalidate('other'));
        self::assertSame(['read'], $provider->grantedScopes());
        self::assertTrue($provider->invalidate('one'));
        self::assertNull($provider->grantedScopes());
    }

    public function testUnknownScopesAndKnownEmptyListAreDifferent(): void
    {
        $provider = $this->createMock(ScopeAwareTokenProvider::class);
        $provider->method('accessToken')->willReturn('token');
        $provider->method('grantedScopes')->willReturn(null, []);
        $security = new Security(['oauth' => new Bearer($provider)]);
        $requirements = [['oauth' => ['read']], []];
        self::assertNotNull($security->credentials($this->request, $requirements));
        self::assertNull($security->credentials($this->request, $requirements));
    }
}
