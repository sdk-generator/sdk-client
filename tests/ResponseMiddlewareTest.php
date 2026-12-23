<?php

declare(strict_types=1);

namespace SDKClient\Tests;

use GuzzleHttp\Psr7\{NoSeekStream, Request, Response, Utils};
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\{RequestInterface, ResponseInterface};
use SDKClient\Authentication\{ApiKey, Bearer};
use SDKClient\Authentication\OAuth2\TokenProvider;
use SDKClient\{Client, Hooks};
use SDKClient\Serializers\FormSerializer;
use SDKClient\Transport\{Redirects, ResponseMiddleware, Retry, Transport};

final class ResponseMiddlewareTest extends TestCase
{
    private const string BASE = 'https://api.example.test/';
    private const array EXPIRED = ['WWW-Authenticate' => 'Bearer error="invalid_token"'];

    public function testRedirectThenRenewalAndRetryUseIndependentLimits(): void
    {
        $tokens = $this->createMock(TokenProvider::class);
        $tokens->expects(self::exactly(4))->method('accessToken')->willReturn('a', 'a', 'b', 'b');
        $tokens->expects(self::once())->method('invalidate')->with('a')->willReturn(true);
        $transport = $this->createMock(Transport::class);
        $first = new Response(302, ['Location' => '../next?x=1#fragment'], 'discard');
        $replies = [$first, new Response(401, self::EXPIRED), new Response(429, ['Retry-After'=>'0']), new Response(200, [], 'final')];
        $sent = $events = [];
        $transport->expects(self::exactly(4))->method('send')->willReturnCallback(
            static function (RequestInterface $r, bool $stream) use (&$sent, &$replies): ResponseInterface {
                self::assertTrue($stream);
                $sent[] = [(string) $r->getUri(), $r->getHeaderLine('Authorization')];
                return array_shift($replies);
            },
        );
        $record = static function (...$values) use (&$events) { $events[] = $values; };
        $client = new Client(self::BASE, transport: $transport,
            middleware: [new Redirects(max: 1), new Retry(attempts: 3)],
            hooks: new Hooks(onRedirect: $record, onRetry: $record));
        $response = $client->get('/v1/start', stream: true, auth: [new Bearer($tokens)]);
        self::assertSame('final', $response->getBody()->getContents());
        self::assertFalse($first->getBody()->isReadable());
        self::assertSame([[302, 2, 'GET'], [401, 3, 0], [429, 4, 0]], $events);
        self::assertSame([
            [self::BASE . 'v1/start', 'Bearer a'], [self::BASE . 'next?x=1', 'Bearer a'],
            [self::BASE . 'next?x=1', 'Bearer b'], [self::BASE . 'next?x=1', 'Bearer b'],
        ], $sent);
    }

    #[TestWith([301])]
    #[TestWith([302])]
    #[TestWith([303])]
    public function testPostBecomesAGetWithoutItsEntity(int $status): void
    {
        $transport = $this->createMock(Transport::class);
        $transport->expects(self::exactly(2))->method('send')->willReturnCallback(
            static function (RequestInterface $r) use ($status): Response {
                if ($r->getUri()->getPath() === '/create') {
                    self::assertSame('POST', $r->getMethod());
                    return new Response($status, ['Location'=>'/result']);
                }
                self::assertSame('GET', $r->getMethod());
                self::assertSame('', (string) $r->getBody());
                self::assertFalse($r->hasHeader('Content-Type'));
                self::assertFalse($r->hasHeader('Content-Length'));
                return new Response(200);
            },
        );
        $api = new Client(self::BASE, transport: $transport, middleware: [new Redirects()]);
        self::assertSame(200, $api->post('/create', ['id'=>1])->status());
    }

    #[TestWith([307, 'POST', '/other'])]
    #[TestWith([308, 'POST', '/other'])]
    #[TestWith([302, 'GET', 'http://api.example.test/other'])]
    #[TestWith([302, 'GET', '//foreign.example.test/'])]
    #[TestWith([302, 'GET', 'https://user@api.example.test/'])]
    #[TestWith([302, 'GET', 'https://api.example.test:8443/'])]
    #[TestWith([302, 'GET', '#part'])]
    #[TestWith([302, 'GET', ['/one','/two']])]
    #[TestWith([302, 'GET', ''])]
    public function testDeclinedRedirectPreservesTheOriginalResponse(int $status, string $method, string|array $location): void
    {
        $server = $this->createMock(Transport::class);
        $server->expects(self::once())->method('send')->willReturn(new Response($status, ['Location'=>$location], 'kept'));
        $api = new Client(self::BASE, transport: $server, middleware: [new Redirects()]);
        self::assertSame('kept', (string) $api->request($method, '/')->getBody());
    }

    public function testOnlyAnExplicitlyAllowedOriginReceivesAnUnsignedRead(): void
    {
        $server = $this->createMock(Transport::class);
        $server->expects(self::exactly(3))->method('send')->willReturnCallback(
            static function (RequestInterface $r): Response {
                $uri = $r->getUri();
                if ($uri->getPath() === '/start') {
                    self::assertSame('Bearer demo', $r->getHeaderLine('Authorization'));
                    self::assertSame('key=abc', $uri->getQuery());
                    return new Response(302, ['Location'=>'https://cdn.example.test/file']);
                }
                self::assertSame(['Host'=>[$uri->getHost()]], $r->getHeaders());
                self::assertSame('', $uri->getQuery());
                return $uri->getPath() === '/file'
                    ? new Response(302, ['Location'=>self::BASE . 'end'])
                    : new Response(200);
            },
        );
        $api = new Client(self::BASE, transport: $server, headers: ['Cookie'=>'private=1','X-Private'=>'secret'],
            auth: [new Bearer('demo'), ApiKey::query('key','abc')],
            allowed_origins: ['https://cdn.example.test'], middleware: [new Redirects()]);
        self::assertSame(200, $api->get('/start')->status());
    }

    public function testPolicyCountersAreLocalAndHeadStaysHead(): void
    {
        $server = $this->createMock(Transport::class);
        $server->expects(self::exactly(4))->method('send')->willReturnCallback(
            static function (RequestInterface $r): Response {
                self::assertSame('HEAD', $r->getMethod());
                return new Response(303, ['Location' => $r->getUri()->getPath() === '/a' ? '/b' : '/a']);
            },
        );
        $api = new Client(self::BASE, transport: $server, middleware: [new Redirects(max: 1)]);
        foreach (['/a', '/b'] as $path) {
            $reply = $api->request('HEAD', $path);
            self::assertSame(303, $reply->status());
            self::assertFalse($reply->allowsBody);
        }
    }

    public function testCustomRetryRequiresExplicitBodyReplayAndRewinds(): void
    {
        $server = $this->createMock(Transport::class);
        $server->expects(self::exactly(2))->method('send')->willReturnCallback(
            static function (RequestInterface $r): Response {
                self::assertSame('data', $r->getBody()->getContents());
                return new Response(502);
            },
        );
        $retry = new Retry(attempts: 2, statuses: [502], methods: ['PUT'], delay: 0, replayBody: true);
        $api = new Client(self::BASE, transport: $server, middleware: [$retry]);
        self::assertSame(502, $api->request('PUT', '/', 'data', 'text/plain')->status());
    }

    public function testNonSeekableBodyIsNotReplayedEvenWhenOptedIn(): void
    {
        $server = $this->createMock(Transport::class);
        $server->expects(self::once())->method('send')->willReturn(new Response(503, ['Retry-After'=>'0'], 'later'));
        $api = new Client(self::BASE, transport: $server, middleware: [new Retry(methods: ['PUT'], replayBody: true)]);
        $stream = new NoSeekStream(Utils::streamFor('one shot'));
        self::assertSame('later', (string) $api->request('PUT', '/', $stream, 'application/octet-stream')->getBody());
    }

    public function testDisabledRenewalStillInvalidatesTheRejectedToken(): void
    {
        $tokens = $this->createMock(TokenProvider::class);
        $tokens->expects(self::once())->method('accessToken')->willReturn('old');
        $tokens->expects(self::once())->method('invalidate')->with('old')->willReturn(true);
        $server = $this->createMock(Transport::class);
        $server->expects(self::once())->method('send')->willReturn(new Response(401, self::EXPIRED));
        $api = new Client(self::BASE, transport: $server, auth: [new Bearer($tokens)], middleware: [new Retry(renewToken: false)]);
        self::assertSame(401, $api->get('/')->status());
    }

    public function testCustomMiddlewareReceivesTheUnsignedRequestAndPsr18BypassesIt(): void
    {
        $server = $this->createMock(Transport::class);
        $server->expects(self::exactly(3))->method('send')->willReturn(new Response(503), new Response(200), new Response(503));
        $policy = $this->createMock(ResponseMiddleware::class);
        $policy->expects(self::exactly(2))->method('after')->willReturnCallback(
            static function (RequestInterface $r, ResponseInterface $reply, int $attempt): ?int {
                self::assertFalse($r->hasHeader('Authorization'));
                return $attempt === 1 && $r->getMethod() === 'GET' && $reply->getStatusCode() === 503 ? 0 : null;
            },
        );
        $api = new Client(self::BASE, transport: $server, auth: [new Bearer('demo')], middleware: [$policy]);
        self::assertSame(200, $api->get('/')->status());
        self::assertSame(503, $api->sendRequest(new Request('GET', self::BASE))->getStatusCode());
    }

    public function testFormAndQueryKeepAssociativeAndNumericObjectKeys(): void
    {
        $fields = ['filters'=>(object) ['color'=>'dark red', 0=>'zero']];
        self::assertSame('filters%5Bcolor%5D=dark%20red&filters%5B0%5D=zero', FormSerializer::query($fields));
        self::assertSame('filters%5Bcolor%5D=dark+red&filters%5B0%5D=zero', FormSerializer::serialize($fields));
    }

    public function testNestedFormMapsAndListsPreserveTheParentOfEveryField(): void
    {
        $fields = [
            'address' => (object) ['home' => (object) ['city' => 'New York']],
            'rows' => [['n' => 1], ['n' => 2]],
        ];
        $expected = 'address%5Bhome%5D%5Bcity%5D=New+York&rows%5B0%5D%5Bn%5D=1&rows%5B1%5D%5Bn%5D=2';
        self::assertSame($expected, FormSerializer::serialize($fields));
        self::assertSame(str_replace('+', '%20', $expected), FormSerializer::query($fields));
    }

    public function testFailedInvalidationClosesTheStreamAndReportsTheFailure(): void
    {
        $provider = $this->createMock(TokenProvider::class);
        $provider->method('accessToken')->willReturn('old');
        $failure = new \RuntimeException('token store unavailable');
        $provider->method('invalidate')->willThrowException($failure);
        $server = $this->createMock(Transport::class);
        $reply = new Response(401, self::EXPIRED, 'discard');
        $server->expects(self::once())->method('send')->willReturn($reply);
        $events = [];
        $api = new Client(self::BASE, transport: $server, auth: [new Bearer($provider)],
            hooks: new Hooks(onError: static function (...$args) use (&$events) { $events[] = $args; }));
        try {
            $api->get('/', stream: true);
            self::fail('Expected invalidation to fail.');
        } catch (\RuntimeException $error) {
            self::assertSame($failure, $error);
            self::assertFalse($reply->getBody()->isReadable());
            self::assertSame([[\RuntimeException::class, 1]], $events);
        }
    }

    public function testDecliningANonSeekableFollowUpKeepsTheOriginalMethod(): void
    {
        $server = $this->createMock(Transport::class);
        $server->expects(self::once())->method('send')->willReturn(new Response(200, [], 'kept'));
        $policy = $this->createMock(ResponseMiddleware::class);
        $next = new Request('HEAD', self::BASE, [], new NoSeekStream(Utils::streamFor('one shot')));
        $policy->method('after')->willReturn($next);
        $api = new Client(self::BASE, transport: $server, middleware: [$policy]);
        self::assertTrue($api->get('/')->allowsBody);
    }

    public function testRetryShorthandCannotDoubleThePolicy(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Client(self::BASE, retries: 2, middleware: [new Retry()]);
    }
}
