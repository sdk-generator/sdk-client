<?php

declare(strict_types=1);

namespace SDKClient\Tests;

use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use InvalidArgumentException;
use JsonException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SDKClient\Authentication\{ApiKey, Basic, Bearer};
use SDKClient\Authentication\OAuth2\TokenProvider;
use SDKClient\Client;
use SDKClient\ContentType;
use SDKClient\Methods;
use SDKClient\Transport\Transport;

final class RecordingTransport implements Transport
{
    public RequestInterface $request;
    public bool $stream;

    public function __construct(public ResponseInterface $response = new Response()) {}

    public function send(RequestInterface $request, bool $stream = false): ResponseInterface
    {
        $this->request = $request;
        $this->stream = $stream;
        return $this->response;
    }
}

final class ClientTest extends TestCase
{
    private RecordingTransport $http;
    private Client $client;

    protected function setUp(): void
    {
        $this->http = new RecordingTransport();
        $this->client = new Client(
            base_uri: 'https://api.example.test/v1/',
            headers: ['Authorization' => 'Bearer test'],
            transport: $this->http,
        );
    }

    public function testPerCallAuthenticationReplacesDefaultsForOneRequest(): void
    {
        $client = new Client(
            base_uri: 'https://api.example.test',
            auth: [new Bearer('first'), ApiKey::header('X-Key', 'tenant')],
            transport: $this->http,
        );

        $client->get('/private');
        self::assertSame(['Bearer first'], $this->http->request->getHeader('Authorization'));
        self::assertSame(['tenant'], $this->http->request->getHeader('X-Key'));

        $client->post('/other', ['id' => 3], auth: [new Basic('ana', 'p:a')]);
        self::assertSame(['Basic ' . base64_encode('ana:p:a')], $this->http->request->getHeader('Authorization'));
        self::assertFalse($this->http->request->hasHeader('X-Key'));
        self::assertSame('{"id":3}', (string) $this->http->request->getBody());

        $client->get('/public', auth: []);
        self::assertFalse($this->http->request->hasHeader('Authorization'));
        self::assertFalse($this->http->request->hasHeader('X-Key'));

        $client->request(Methods::GET, '/private', stream: true);
        self::assertTrue($this->http->stream);
        self::assertSame(['Bearer first'], $this->http->request->getHeader('Authorization'));
        self::assertSame(['tenant'], $this->http->request->getHeader('X-Key'));
    }

    public function testOptingOutAlsoSkipsAnInheritedAuthorizationHeader(): void
    {
        $this->client->get('public', auth: []);
        self::assertFalse($this->http->request->hasHeader('Authorization'));
        $this->client->get('private');
        self::assertSame('Bearer test', $this->http->request->getHeaderLine('Authorization'));
    }

    public function testProviderIsOnlyUsedForAuthenticatedCallsToThisOrigin(): void
    {
        $provider = $this->createMock(TokenProvider::class);
        $provider->expects(self::exactly(2))->method('accessToken')->willReturn('one', 'two');
        $provider->expects(self::never())->method('invalidate');
        $client = new Client('https://api.example.test', transport: $this->http, auth: [new Bearer($provider)]);

        $client->get('/private');
        self::assertSame('Bearer one', $this->http->request->getHeaderLine('Authorization'));
        $client->get('/public', auth: []);
        self::assertFalse($this->http->request->hasHeader('Authorization'));

        $complete = new Request('GET', 'https://other.example.test/', ['Authorization' => 'Bearer own']);
        $client->sendRequest($complete);
        self::assertSame($complete, $this->http->request);
        self::assertSame('Bearer own', $this->http->request->getHeaderLine('Authorization'));

        $client->get('/private');
        self::assertSame('Bearer two', $this->http->request->getHeaderLine('Authorization'));
        $this->expectException(InvalidArgumentException::class);
        $client->get('//other.example.test/private');
    }

    public function testInvalidProviderTokenDoesNotReachTransport(): void
    {
        $provider = $this->createStub(TokenProvider::class);
        $provider->method('accessToken')->willReturn("secret\r\nInjected: true");
        try {
            $this->client->get('private', auth: [new Bearer($provider)]);
            self::fail('An invalid token reached the transport.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringNotContainsString('secret', $exception->getMessage());
            self::assertFalse(isset($this->http->request));
        }
    }

    public function testEnumMethodsAndCustomStringsUseTheSameRequestPath(): void
    {
        $this->client->request(Methods::PATCH, 'user', ['id' => 42], ContentType::JSON);
        self::assertSame('PATCH', $this->http->request->getMethod());
        self::assertSame('application/json', $this->http->request->getHeaderLine('Content-Type'));
        self::assertSame('{"id":42}', (string) $this->http->request->getBody());

        $this->client->request('PROPFIND', 'user', ['id' => 42], 'application/vnd.example+xml');
        self::assertSame('PROPFIND', $this->http->request->getMethod());
        self::assertSame('application/vnd.example+xml', $this->http->request->getHeaderLine('Content-Type'));
        self::assertStringContainsString('<id>42</id>', (string) $this->http->request->getBody());
    }

    public function testJsonRequestAndProblemResponseAreIndependent(): void
    {
        $this->http->response = new Response(422, ['Content-Type' => 'Application/Problem+JSON; charset=utf-8'], '{"title":"Email"}');
        $response = $this->client->post('users', (object) ['id' => 42]);
        $request = $this->http->request;

        self::assertSame('https://api.example.test/v1/users', (string) $request->getUri());
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
        self::assertSame('{"id":42}', (string) $request->getBody());
        self::assertSame('Bearer test', $request->getHeaderLine('Authorization'));
        self::assertSame(422, $response->status());
        self::assertSame('Email', $response->data()->title);
    }

    public function testXmlToBinaryPreservesBytesUntilConsumption(): void
    {
        $bytes = "%PDF-\0\xFF";
        $this->http->response = new Response(200, ['Content-Type' => 'application/pdf'], $bytes);
        $response = $this->client->post('/invoices', ['name' => 'A & B'], 'application/xml', stream: true);

        self::assertTrue($this->http->stream);
        self::assertStringContainsString('<name>A &amp; B</name>', (string) $this->http->request->getBody());
        self::assertSame(0, $response->getBody()->tell());
        self::assertSame($bytes, $response->getBody()->getContents());
    }

    public function testHeadersAreOverriddenOnlyForOneRequest(): void
    {
        $this->client->request('PATCH', 'user', 'test', headers: ['authorization' => 'Bearer other', 'Content-Type' => 'text/plain']);
        $request = $this->http->request;
        self::assertSame(['Bearer other'], $request->getHeader('Authorization'));
        self::assertSame('test', (string) $request->getBody());

        $this->client->get('user');
        $request = $this->http->request;
        self::assertSame(['Bearer test'], $request->getHeader('Authorization'));
        self::assertFalse($request->hasHeader('Content-Type'));
    }

    public function testQueryAndFormPreserveRepeatedNamesAndEncodeSpacesDifferently(): void
    {
        $input = ['tag' => ['a b', 'c&d'], 'active' => true];
        $this->client->get('users', $input);
        self::assertSame('tag=a%20b&tag=c%26d&active=true', $this->http->request->getUri()->getQuery());

        $this->http->response = new Response(200, ['Content-Type' => 'application/x-www-form-urlencoded'], 'tag=a+b&tag=c%26d');
        $response = $this->client->post('users', $input, 'application/x-www-form-urlencoded');
        self::assertSame('tag=a+b&tag=c%26d&active=true', (string) $this->http->request->getBody());
        self::assertSame(['a b', 'c&d'], $response->data()->tag);
    }

    public function testMultipartUsesItsRealBoundaryAndPreservesRepeatedParts(): void
    {
        $this->client->post('photos', [
            ['name' => 'file', 'filename' => 'a.bin', 'contents' => Utils::streamFor("a\0b")],
            ['name' => 'file', 'filename' => 'b.txt', 'contents' => 'hello'],
        ], 'multipart/form-data');

        $request = $this->http->request;
        $type = $request->getHeaderLine('Content-Type');
        self::assertStringStartsWith('multipart/form-data; boundary=', $type);
        $bytes = (string) $request->getBody();
        self::assertStringStartsWith('--' . explode('boundary=', $type)[1], $bytes);
        self::assertSame(2, substr_count($bytes, 'name="file"'));
        self::assertStringContainsString("a\0b", $bytes);
    }

    public function testXmlAndYamlAreSelectedByTheResponse(): void
    {
        $this->http->response = new Response(200, ['Content-Type' => 'application/xml'],
            '<user xmlns:x="urn:user" id="42"><x:name><![CDATA[Ana & David]]></x:name></user>');
        $xml = $this->client->post('users', ['id' => 42], 'application/yaml');
        $user = $xml->data();
        self::assertInstanceOf(\SimpleXMLElement::class, $user);
        self::assertSame('42', (string) $user['id']);
        self::assertSame('Ana & David', (string) $user->xpath('x:name')[0]);
        $yaml = (string) $this->http->request->getBody();

        $this->http->response = new Response(200, ['Content-Type' => 'application/yaml'], $yaml);
        self::assertSame(42, $this->client->get('users')->data()->id);
    }

    public function testXmlFieldNamesCannotProduceMalformedOrRenamedElements(): void
    {
        $this->client->post('users', ['first-name' => ['año' => 2026]], 'application/xml');
        self::assertStringContainsString('<año>2026</año>', (string) $this->http->request->getBody());

        foreach (['first name', 'ns:id', '3rd'] as $name) {
            try {
                $this->client->post('users', [$name => 'a'], 'application/xml');
                self::fail("Invalid field $name accepted");
            } catch (\UnexpectedValueException $error) {
                self::assertStringContainsString($name, $error->getMessage());
            }
        }
    }

    public function testDecodingOnlyHappensOnDemand(): void
    {
        $this->http->response = new Response(502, ['Content-Type' => 'application/json'], '<html>');
        $response = $this->client->get('users');
        self::assertSame(502, $response->status());
        $this->expectException(JsonException::class);
        $response->data();
    }

    public function testNoContentDoesNotRequireAJsonDocument(): void
    {
        $this->http->response = new Response(204, ['Content-Type' => 'application/json']);
        self::assertNull($this->client->request('DELETE', 'users/1')->data());
        $this->http->response = new Response(200, ['Content-Type' => 'application/json']);
        self::assertNull($this->client->request(Methods::HEAD, 'users/1')->data());
    }

    public function testQueryKeepsTheOriginalUriAndNamedFields(): void
    {
        $this->client->get('/search?lang=es', ['filter' => ['name' => 'A & B']]);
        self::assertSame('lang=es&filter%5Bname%5D=A%20%26%20B', $this->http->request->getUri()->getQuery());
    }

    public function testRelativeRequestsCannotForwardCredentialsElsewhere(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client->get('//other.example.test/path');
    }

    public function testPsr18RequestBypassesSdkDefaultsAndCustomEncoding(): void
    {
        $this->http->response = new Response(302, ['Location' => '/next']);
        $request = new Request('POST', 'https://other.example.test/', [], 'original');
        $response = $this->client->sendRequest($request);

        self::assertSame(302, $response->getStatusCode());
        self::assertFalse($this->http->request->hasHeader('Authorization'));
        self::assertSame('original', (string) $this->http->request->getBody());
    }
}
