<?php

declare(strict_types=1);

namespace SDKClient\Tests;

use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\RequestExceptionInterface;
use Psr\Http\Message\StreamInterface;
use SDKClient\Authentication\Bearer;
use SDKClient\Authentication\OAuth2\TokenProvider;
use SDKClient\Client;
use SDKClient\Transport\{Redirects, Retry};

final class CurlTransportTest extends TestCase
{
    public function testUnreadableRequestBodyIsARequestFailure(): void
    {
        $body = $this->createMock(StreamInterface::class);
        $body->method('isSeekable')->willReturn(true);
        $body->method('tell')->willReturn(3);
        $error = new \RuntimeException('Cannot rewind');
        $body->method('rewind')->willThrowException($error);
        $request = new Request('POST', 'https://api.example.test/', [], $body);

        try {
            (new Client('https://api.example.test/'))->sendRequest($request);
            self::fail('Expected the rewind to fail before connecting');
        } catch (RequestExceptionInterface $exception) {
            self::assertSame($request, $exception->getRequest());
            self::assertSame($error, $exception->getPrevious());
        }
    }

    public function testLiveRedirectAndTokenRenewalDiscardOnlyIntermediateStreams(): void
    {
        $server = proc_open([PHP_BINARY, __DIR__ . '/fixtures/replay.php'], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($server);
        try {
            $provider = $this->createMock(TokenProvider::class);
            $provider->expects(self::exactly(4))->method('accessToken')->willReturn('old', 'old', 'new', 'new');
            $provider->expects(self::once())->method('invalidate')->with('old')->willReturn(true);
            $client = new Client('http://' . trim(fgets($pipes[1])), timeout: 5,
                auth: [new Bearer($provider)], middleware: [new Redirects(max: 1), new Retry(attempts: 3)]);
            $response = $client->get('/start', stream: true);
            self::assertSame(200, $response->status());
            self::assertSame(0, $response->getBody()->tell());
            self::assertSame('done', $response->getBody()->getContents());
        } finally {
            fclose($pipes[1]);
            proc_terminate($server);
            proc_close($server);
        }
    }

    public function testSecondRequestCanRunWhileReadingTheFirstResponse(): void
    {
        $server = proc_open([PHP_BINARY, __DIR__ . '/fixtures/http.php'], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($server);
        try {
            $client = new Client('http://' . trim(fgets($pipes[1])), timeout: 5);
            $feed = $client->get('/feed?key=private-stream-key', stream: true);
            self::assertStringNotContainsString('private-stream-key', print_r($feed->getBody(), true));
            self::assertSame(0, $feed->getBody()->tell());
            $records = $feed->data();
            self::assertSame(1, $records->current()->id);

            $response = $client->get('/user');
            self::assertSame(422, $response->status());
            self::assertFalse($response->http->hasHeader('Content-Encoding'));
            self::assertSame('Missing name', $response->data()->title);

            $records->next();
            self::assertSame(2, $records->current()->id);
            $records->next();
            self::assertFalse($records->valid());
        } finally {
            fclose($pipes[1]);
            proc_terminate($server);
            proc_close($server);
        }
    }
}
