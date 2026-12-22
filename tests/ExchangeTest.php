<?php

declare(strict_types=1);

namespace SDKClient\Tests;

use GuzzleHttp\Psr7\{Request, Response, Utils};
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\{DataProvider, PreserveGlobalState, RunInSeparateProcess};
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\{RequestInterface, StreamInterface};
use SDKClient\Authentication\{ApiKey, Bearer};
use SDKClient\Authentication\OAuth2\{ClientCredentials, TokenProvider};
use SDKClient\{Client, Hooks};
use SDKClient\Exceptions\RequestException;
use SDKClient\Transport\Transport;

final class ExchangeTest extends TestCase
{
    private const string BASE = 'https://api.example.test';
    private const string CHALLENGE = 'Bearer realm="users,accounts", error="invalid_token"';

    public function testRetryUsesNewTokenWithoutASecondLookupAtRejection(): void
    {
        $tokens = $this->createMock(TokenProvider::class);
        $tokens->expects(self::exactly(2))->method('accessToken')->willReturn('first', 'second');
        $tokens->expects(self::once())->method('invalidate')->with('first')->willReturn(true);

        $body = Utils::streamFor('expired');
        $server = $this->createMock(Transport::class);
        $server->expects(self::exactly(2))->method('send')->willReturnCallback(
            static function (RequestInterface $request) use ($body): Response {
                self::assertSame('eu.example.test', $request->getUri()->getHost());
                return match ($request->getHeaderLine('Authorization')) {
                    'Bearer first' => new Response(401, ['WWW-Authenticate' => 'Basic realm="a", ' . self::CHALLENGE], $body),
                    'Bearer second' => new Response(200),
                };
            },
        );

        $events = [];
        $record = static function (...$arguments) use (&$events) { $events[] = $arguments; };
        $client = new Client(
            self::BASE, transport: $server, auth: [new Bearer($tokens)], retries: 1,
            hooks: new Hooks(beforeSend: $record, afterResponse: $record, onRetry: $record),
            middleware: [static function (RequestInterface $request): RequestInterface {
                self::assertFalse($request->hasHeader('Authorization'));
                return $request->withUri($request->getUri()->withHost('eu.example.test'));
            }],
            allowed_origins: ['https://eu.example.test'],
        );
        self::assertSame(200, $client->get('/users')->status());
        self::assertFalse($body->isReadable());
        self::assertSame([['GET', 1], [401, 1], [401, 2, 0], ['GET', 2], [200, 2]], $events);
    }

    public function testLateRejectionDoesNotInvalidateTheNextGrant(): void
    {
        $server = $this->createMock(Transport::class);
        $server->expects(self::exactly(2))->method('send')->willReturn(
            new Response(200, ['Content-Type' => 'application/json'], '{"token_type":"Bearer","access_token":"A","expires_in":60}'),
            new Response(200, ['Content-Type' => 'application/json'], '{"token_type":"Bearer","access_token":"B","expires_in":60}'),
        );
        $events = [];
        $provider = new ClientCredentials(
            self::BASE . '/token', 'app', 'secret', transport: $server,
            onTokenAcquired: static function (?int $ttl) use (&$events) { $events[] = $ttl; },
            onInvalidate: static function () use (&$events) { $events[] = 'discard'; },
        );
        self::assertSame('A', $provider->accessToken());
        self::assertTrue($provider->invalidate('A'));
        self::assertSame('B', $provider->accessToken());
        self::assertFalse($provider->invalidate('A'));
        self::assertSame('B', $provider->accessToken());
        self::assertSame([60, 'discard', 60], $events);
    }

    public function testOneUseTokenCanBeRetriedOnceEvenWithoutACachedValue(): void
    {
        $endpoint = $this->createMock(Transport::class);
        $endpoint->expects(self::exactly(2))->method('send')->willReturnCallback(
            static fn() => new Response(200, ['Content-Type' => 'application/json'], '{"token_type":"Bearer","access_token":"once"}'),
        );
        $provider = new ClientCredentials(self::BASE . '/token', 'app', 'secret', transport: $endpoint);
        $api = $this->createMock(Transport::class);
        $api->expects(self::exactly(2))->method('send')->willReturnCallback(
            static fn() => new Response(401, ['WWW-Authenticate' => ['Basic realm="other"', self::CHALLENGE]]),
        );

        $client = new Client(self::BASE, transport: $api, retries: 5);
        self::assertSame(401, $client->get('/', auth: [new Bearer($provider)])->status());
    }

    public function testForeignCredentialCannotReadTheOtherCredentials(): void
    {
        $other = $this->createMock(\SDKClient\Authentication\Authentication::class);
        $other->expects(self::never())->method('apply');
        $server = $this->createMock(Transport::class);
        $server->expects(self::never())->method('send');
        $client = new Client(self::BASE, transport: $server);
        $this->expectException(InvalidArgumentException::class);
        $client->get('/', auth: [new Bearer('private'), $other]);
    }

    public static function rejections(): iterable
    {
        yield 'post' => ['POST', 401, self::CHALLENGE, true, 2];
        yield 'opt out' => ['GET', 401, self::CHALLENGE, true, 0];
        yield 'other scheme' => ['GET', 401, 'Bearer realm="a", Basic error=invalid_token', false, 1];
        yield 'quoted text' => ['GET', 401, 'Bearer realm="x, error=invalid_token, y"', false, 1];
        yield 'missing challenge' => ['GET', 401, '', false, 1];
        yield 'scope' => ['GET', 403, self::CHALLENGE, false, 1];
    }

    #[DataProvider('rejections')]
    public function testSingleAttempt(string $method, int $status, string $challenge, bool $invalidate, int $retries): void
    {
        $provider = $this->createMock(TokenProvider::class);
        $provider->expects(self::once())->method('accessToken')->willReturn('sample');
        $provider->expects($invalidate ? self::once() : self::never())->method('invalidate')->with('sample')->willReturn(true);
        $server = $this->createMock(Transport::class);
        $server->expects(self::once())->method('send')->willReturn(new Response($status, ['WWW-Authenticate' => $challenge]));
        $client = new Client(self::BASE, transport: $server, auth: [new Bearer($provider)], retries: $retries);
        self::assertSame($status, $client->request($method, '/')->status());
    }

    public static function temporaryFailures(): iterable
    {
        yield 'rate limit' => ['GET', 429, '0', null, 2];
        yield 'http date' => ['HEAD', 503, 'Sun, 06 Nov 1994 08:49:37 GMT', null, 2];
        yield 'no delay' => ['GET', 503, '', null, 1];
        yield 'invalid delay' => ['GET', 503, '-1', null, 1];
        yield 'too long' => ['GET', 503, '60', null, 1];
        yield 'has body' => ['GET', 503, '0', 'data', 1];
        yield 'write' => ['POST', 429, '0', null, 1];
        yield 'unrelated error' => ['GET', 500, '0', null, 1];
    }

    #[DataProvider('temporaryFailures')]
    public function testRetryAfter(string $method, int $status, string $delay, ?string $body, int $count): void
    {
        $server = $this->createMock(Transport::class);
        $server->expects(self::exactly($count))->method('send')->willReturnCallback(
            static fn() => new Response($status, ['Retry-After' => $delay], 'final'),
        );
        $client = new Client(self::BASE, transport: $server, retries: 1);
        $result = $client->request($method, '/', $body);
        self::assertSame('final', $result->getBody()->getContents());
    }

    public function testPsrBypassesHooksCredentialsAndRouting(): void
    {
        $raw = new Request('GET', 'https://another.example.test');
        $fail = static fn() => self::fail('SDK configuration applied to a PSR-18 request');
        $server = $this->createMock(Transport::class);
        $server->expects(self::once())->method('send')->with(self::identicalTo($raw))
            ->willReturn(new Response(429, ['Retry-After' => '0']));
        $client = new Client(self::BASE, transport: $server, auth: [new Bearer('sdk')], retries: 1,
            hooks: new Hooks(beforeSend: $fail), middleware: [$fail]);
        self::assertSame(429, $client->sendRequest($raw)->getStatusCode());
    }

    public static function forbiddenRoutes(): iterable
    {
        yield 'new host' => [static fn($r) => $r->withUri($r->getUri()->withHost('other.example.test'))];
        yield 'wrong port' => [static fn($r) => $r->withUri($r->getUri()->withPort(444))];
        yield 'downgrade' => [static fn($r) => $r->withUri($r->getUri()->withScheme('http'))];
        yield 'host override' => [static fn($r) => $r->withHeader('Host', 'other.example.test')];
    }

    #[DataProvider('forbiddenRoutes')]
    public function testRoutingPrecedesTokenAcquisition(callable $route): void
    {
        $provider = $this->createMock(TokenProvider::class);
        $provider->expects(self::never())->method('accessToken');
        $server = $this->createMock(Transport::class);
        $server->expects(self::never())->method('send');
        $client = new Client(self::BASE, transport: $server, auth: [new Bearer($provider)], middleware: [$route]);
        $this->expectException(InvalidArgumentException::class);
        $client->get('/');
    }

    #[RunInSeparateProcess, PreserveGlobalState(false)]
    public function testCurlFailureKeepsTheUnsignedRequestAndOnlyReportsTheErrorClass(): void
    {
        $body = $this->createMock(StreamInterface::class);
        $body->method('getSize')->willThrowException(new \RuntimeException('private data'));
        $events = [];
        $client = new Client(self::BASE, auth: [
            new Bearer('private-token'), ApiKey::header('X-Key', 'private-header'),
            ApiKey::query('key', 'private-query'), ApiKey::cookie('key', 'private-cookie'),
        ], hooks: new Hooks(onError: static function (...$args) use (&$events) { $events[] = $args; }));
        try {
            $client->post('/upload', $body, 'application/octet-stream');
            self::fail('Expected failure before sending');
        } catch (RequestException $e) {
            self::assertFalse(class_exists(\SDKClient\Response::class, false));
            self::assertSame([[RequestException::class, 1]], $events);
            $request = $e->getRequest();
            self::assertSame('', $request->getUri()->getQuery());
            foreach (['Authorization', 'Cookie', 'X-Key'] as $name) {
                self::assertFalse($request->hasHeader($name));
            }
        }
    }
}
