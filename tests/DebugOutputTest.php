<?php

declare(strict_types=1);

namespace SDKClient\Tests;

use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response as HttpResponse;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use SDKClient\Authentication\OAuth2\ClientCredentials;
use SDKClient\Client;
use SDKClient\Exceptions\{ClientException, NetworkException, OAuth2Exception, RequestException};
use SDKClient\Response;
use SDKClient\Transport\Transport;

final class DebugOutputTest extends TestCase
{
    private static function dump(object $object): string
    {
        ob_start();
        try {
            var_dump($object);
            return print_r($object, true) . ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    public function testExceptionContextExcludesTheEntireRequestAndExceptionChain(): void
    {
        $request = new Request('POST', 'https://api.example.test/private-path?other=test-query', [
            'Authorization' => 'Bearer test-token',
            'Cookie' => 'session=test-cookie',
            'X-Custom' => 'test-key',
        ], 'test-body');
        $cause = new \RuntimeException('test-cause');
        $errors = [
            new ClientException($request, 'test-message', 28, $cause),
            new NetworkException($request, 'test-message', 28, $cause),
            new RequestException($request, 'test-message', 28, $cause),
            new OAuth2Exception('test-message', 28, $cause),
        ];

        foreach ($errors as $error) {
            self::assertSame(['type' => $error::class, 'code' => 28], $error->logContext());
            self::assertSame($error->logContext(), $error->__debugInfo());
            $dump = self::dump($error);
            self::assertStringNotContainsString('test-', $dump);
            self::assertStringNotContainsString('private-path', $dump);
            self::assertSame($cause, $error->getPrevious());
            self::assertSame('test-message', $error->getMessage());
            if ($error instanceof ClientException) {
                self::assertSame($request, $error->getRequest());
            }
        }
        self::assertSame(0, $request->getBody()->tell());
    }

    public function testTokenEndpointFailuresHideBasicAndFormCredentials(): void
    {
        $transport = $this->createStub(Transport::class);
        $transport->method('send')->willReturnCallback(static function (RequestInterface $request): never {
            throw new NetworkException($request, 'Timeout', 28);
        });
        foreach ([false, true] as $inBody) {
            $provider = new ClientCredentials(
                'https://auth.example.test/token?tenant=test-tenant',
                'app', 'test-secret', secretInBody: $inBody, transport: $transport,
            );
            self::assertStringNotContainsString('test-', self::dump($provider));
            try {
                $provider->accessToken();
                self::fail('Expected a simulated network failure.');
            } catch (NetworkException $error) {
                $dump = self::dump($error);
                self::assertStringNotContainsString('test-', $dump);
                self::assertStringNotContainsString(base64_encode('app:test-secret'), $dump);

                $request = $error->getRequest();
                if ($inBody) {
                    self::assertStringContainsString('client_secret=test-secret', (string) $request->getBody());
                } else {
                    self::assertSame('Basic ' . base64_encode('app:test-secret'), $request->getHeaderLine('Authorization'));
                }
            }
        }
    }

    public function testClientAndResponseHideHeadersAndBodyWithoutReadingTheStream(): void
    {
        $client = new Client('https://api.example.test/?tenant=test-tenant', headers: ['X-Secret' => 'test-key']);
        $response = new Response(new HttpResponse(200, ['Set-Cookie' => 'id=test-cookie'], 'test-body'));

        self::assertStringNotContainsString('test-', self::dump($client));
        self::assertStringNotContainsString('test-', self::dump($response));
        self::assertSame(['status' => 200], $response->__debugInfo());
        self::assertSame(0, $response->getBody()->tell());
        self::assertSame('test-body', $response->getBody()->getContents());
    }
}
