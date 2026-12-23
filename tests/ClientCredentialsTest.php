<?php

declare(strict_types=1);

namespace SDKClient\Tests;

use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use SDKClient\Authentication\Bearer;
use SDKClient\Authentication\OAuth2\ClientCredentials;
use SDKClient\Client;
use SDKClient\Exceptions\OAuth2Exception;
use SDKClient\Transport\Transport;

final class ClientCredentialsTest extends TestCase
{
    private Transport&MockObject $server;
    private int $now = 1000;

    protected function setUp(): void
    {
        $this->server = $this->createMock(Transport::class);
    }

    /** @param list<string> $scopes */
    private function provider(array $scopes = [], bool $secretInBody = false): ClientCredentials
    {
        return new ClientCredentials(
            tokenUrl: 'https://auth.example.test/oauth/token?tenant=1',
            clientId: 'app:id',
            clientSecret: 's +%&:',
            scopes: $scopes,
            secretInBody: $secretInBody,
            transport: $this->server,
            clock: fn(): int => $this->now,
        );
    }

    private static function json(string $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json; charset=UTF-8'], $body);
    }

    public function testFirstPrivateCallObtainsATokenForTheApiOnly(): void
    {
        $this->server->expects(self::once())->method('send')->willReturnCallback(
            static function (RequestInterface $request): Response {
                self::assertSame('POST', $request->getMethod());
                self::assertSame('https://auth.example.test/oauth/token?tenant=1', (string) $request->getUri());
                self::assertSame('application/json', $request->getHeaderLine('Accept'));
                self::assertSame('application/x-www-form-urlencoded', $request->getHeaderLine('Content-Type'));
                self::assertSame(['Basic ' . base64_encode('app%3Aid:s+%2B%25%26%3A')], $request->getHeader('Authorization'));
                self::assertFalse($request->hasHeader('X-Account'));
                self::assertSame('grant_type=client_credentials&scope=users.read+users.write', (string) $request->getBody());
                return self::json('{"token_type":"bearer","access_token":"sample","expires_in":"3600","scope":"users.write users.read"}');
            }
        );
        $api = $this->createMock(Transport::class);
        $api->expects(self::exactly(3))->method('send')->willReturnCallback(
            static function (RequestInterface $request): Response {
                $public = $request->getUri()->getPath() === '/public';
                self::assertSame($public ? [] : ['Bearer sample'], $request->getHeader('Authorization'));
                self::assertSame('account', $request->getHeaderLine('X-Account'));
                return new Response(204);
            }
        );
        $client = new Client(
            'https://api.example.test',
            headers: ['X-Account' => 'account'],
            transport: $api,
            auth: [new Bearer($this->provider(['users.read', 'users.write']))],
        );
        $client->get('/public', auth: []);
        $client->get('/users');
        $client->post('/users', ['name' => 'Ana']);
    }

    public function testFormCredentialsAreOptInAndDoNotIncludeBasicOrEmptyScope(): void
    {
        $this->server->expects(self::once())->method('send')->willReturnCallback(
            static function (RequestInterface $request): Response {
                self::assertFalse($request->hasHeader('Authorization'));
                self::assertSame('grant_type=client_credentials&client_id=app%3Aid&client_secret=s+%2B%25%26%3A', (string) $request->getBody());
                return self::json('{"token_type":"Bearer","access_token":"hidden-token","expires_in":60}');
            }
        );
        $provider = $this->provider(secretInBody: true);
        self::assertSame('hidden-token', $provider->accessToken());
        $dump = print_r($provider, true);
        self::assertStringNotContainsString('hidden-token', $dump);
        self::assertStringNotContainsString('s +%&:', $dump);
    }

    public function testReuseEarlyRenewalShortLifetimeAndExplicitInvalidation(): void
    {
        $this->server->expects(self::exactly(4))->method('send')->willReturn(
            self::json('{"access_token":"first","token_type":"Bearer","expires_in":3600,"refresh_token":"unused"}'),
            self::json('{"access_token":"short","token_type":"Bearer","expires_in":5}'),
            self::json('{"access_token":"new","token_type":"Bearer","expires_in":60}'),
            self::json('{"access_token":"last","token_type":"Bearer","expires_in":60}'),
        );
        $provider = $this->provider();
        self::assertSame('first', $provider->accessToken());
        $this->now += 3569;
        self::assertSame('first', $provider->accessToken());
        ++$this->now;
        self::assertSame('short', $provider->accessToken());
        $this->now += 4;
        self::assertSame('short', $provider->accessToken());
        ++$this->now;
        self::assertSame('new', $provider->accessToken());
        $provider->invalidate();
        self::assertSame('last', $provider->accessToken());
    }

    public function testRenewalMarginBelongsToTheProvider(): void
    {
        $this->server->expects(self::exactly(2))->method('send')->willReturn(
            self::json('{"token_type":"Bearer","access_token":"a","expires_in":60}'),
            self::json('{"token_type":"Bearer","access_token":"b","expires_in":60}'),
        );
        $provider = new ClientCredentials('https://auth.example.test/token', 'app', 'secret',
            transport: $this->server, clock: fn(): int => $this->now, renewBefore: 15);
        self::assertSame('a', $provider->accessToken());
        $this->now += 44;
        self::assertSame('a', $provider->accessToken());
        ++$this->now;
        self::assertSame('b', $provider->accessToken());
    }

    public function testNoLifetimeAndNoSharedStateBetweenProviders(): void
    {
        $this->server->expects(self::exactly(3))->method('send')->willReturn(
            self::json('{"access_token":"once","token_type":"Bearer"}'),
            self::json('{"access_token":"a","token_type":"Bearer","expires_in":90}'),
            self::json('{"access_token":"b","token_type":"Bearer","expires_in":90}'),
        );
        $a = $this->provider();
        $b = $this->provider();
        self::assertSame('once', $a->accessToken());
        self::assertSame('a', $a->accessToken());
        self::assertSame('b', $b->accessToken());
        self::assertSame('a', $a->accessToken());
    }

    /** @return iterable<string, array{string, int}> */
    public static function failures(): iterable
    {
        yield 'rejected' => ['{"error":"invalid_client","error_description":"do-not-echo"}', 401];
        yield 'server error' => ['<html>do-not-echo</html>', 503];
        yield 'malformed' => ['{', 200];
        yield 'missing type' => ['{"access_token":"do-not-echo"}', 200];
        yield 'other scheme' => ['{"access_token":"a","token_type":"MAC"}', 200];
        yield 'empty token' => ['{"access_token":"","token_type":"Bearer"}', 200];
        yield 'expired' => ['{"access_token":"a","token_type":"Bearer","expires_in":0}', 200];
        yield 'bad lifetime' => ['{"access_token":"a","token_type":"Bearer","expires_in":"1h"}', 200];
        yield 'missing grant' => ['{"access_token":"a","token_type":"Bearer","scope":"users.read"}', 200];
    }

    #[DataProvider('failures')]
    public function testFailuresStopTheApiCallAndAreNeverCached(string $body, int $status): void
    {
        $this->server->expects(self::exactly(2))->method('send')->willReturn(
            self::json($body, $status),
            self::json('{"access_token":"ok","token_type":"Bearer"}'),
        );
        $api = $this->createMock(Transport::class);
        $api->expects(self::never())->method('send');
        $provider = $this->provider(['users.write']);
        $client = new Client('https://api.example.test', transport: $api, auth: [new Bearer($provider)]);
        try {
            $client->post('/users', ['name' => 'Ana']);
            self::fail('Expected a token failure.');
        } catch (OAuth2Exception $error) {
            self::assertStringNotContainsString('do-not-echo', $error->getMessage());
            self::assertSame($status === 200 ? 0 : $status, $error->getCode());
        }
        self::assertSame('ok', $provider->accessToken());
    }

    public function testInvalidBearerIsDiscardedInsteadOfPoisoningTheCache(): void
    {
        $this->server->expects(self::exactly(2))->method('send')->willReturn(
            self::json('{"access_token":"bad token","token_type":"Bearer","expires_in":60}'),
            self::json('{"access_token":"ok","token_type":"Bearer"}'),
        );
        $provider = $this->provider();
        $api = $this->createMock(Transport::class);
        $api->expects(self::never())->method('send');
        try {
            (new Client('https://api.example.test', transport: $api, auth: [new Bearer($provider)]))->get('/');
            self::fail('Invalid bearer accepted.');
        } catch (InvalidArgumentException) {
            self::assertSame('ok', $provider->accessToken());
        }
    }

    /** @return iterable<string, array{string}> */
    public static function unsafeUrls(): iterable
    {
        yield 'plain HTTP' => ['http://auth.example.test/oauth/token'];
        yield 'user info' => ['https://user:pass@auth.example.test/token'];
        yield 'fragment' => ['https://auth.example.test/token#fragment'];
    }

    #[DataProvider('unsafeUrls')]
    public function testUnsafeTokenUrlFailsBeforeSending(string $url): void
    {
        $this->server->expects(self::never())->method('send');
        $this->expectException(InvalidArgumentException::class);
        new ClientCredentials($url, 'app', 'secret', transport: $this->server);
    }
}
