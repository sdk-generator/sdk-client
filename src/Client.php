<?php

declare(strict_types=1);

namespace SDKClient;

use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriComparator;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use InvalidArgumentException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use SDKClient\Authentication\Authentication;
use SDKClient\Serializers\FormSerializer;
use SDKClient\Transport\CurlTransport;
use SDKClient\Transport\Exchange;
use SDKClient\Transport\Transport;

final readonly class Client implements ClientInterface
{
    private UriInterface $base;
    private Transport $transport;
    private Exchange $exchange;

    /** @var list<UriInterface> */
    private array $origins;

    /** @var array<string, string> */
    private array $headers;

    /**
     * @param array<string, string> $headers
     * @param list<Authentication> $auth
     * @param list<callable(RequestInterface): RequestInterface> $middleware
     * @param list<string|UriInterface> $allowed_origins Additional trusted HTTPS origins for this client.
     */
    public function __construct(
        string|UriInterface $base_uri,
        private ?string $content_type = null,
        float $timeout = 30,
        array $headers = [],
        float $connect_timeout = 10,
        ?Transport $transport = null,
        private array $auth = [],
        int $retries = 0,
        ?Hooks $hooks = null,
        private array $middleware = [],
        array $allowed_origins = [],
    ) {
        $this->base = Utils::uriFor($base_uri);
        if (!in_array($this->base->getScheme(), ['http', 'https'], true) || $this->base->getHost() === '' || $this->base->getUserInfo() !== '') {
            throw new InvalidArgumentException('An absolute HTTP or HTTPS base URI is required.');
        }

        $origins = [$this->base];
        foreach ($allowed_origins as $origin) {
            $uri = Utils::uriFor($origin);
            if ($uri->getScheme() !== 'https' || $uri->getHost() === '' || $uri->getUserInfo() !== ''
                || !in_array($uri->getPath(), ['', '/'], true) || $uri->getQuery() !== '' || $uri->getFragment() !== '') {
                throw new InvalidArgumentException('Additional origins must be HTTPS origins without a path, query or credentials.');
            }
            $origins[] = $uri;
        }
        $this->origins = $origins;
        $this->headers = array_change_key_case($headers);
        $this->transport = $transport ?? new CurlTransport($timeout, $connect_timeout);
        $this->exchange = new Exchange($this->transport, $retries, $hooks);
    }

    /** @return array{transport: class-string} */
    public function __debugInfo(): array
    {
        return ['transport' => $this->transport::class];
    }

    /**
     * @param array<string, mixed> $query
     * @param list<Authentication>|null $auth
     */
    public function get(string $uri, array $query = [], bool $stream = false, ?array $auth = null): Response
    {
        return $this->request(Methods::GET, $uri, query: $query, stream: $stream, auth: $auth);
    }

    /** @param list<Authentication>|null $auth */
    public function post(
        string $uri,
        mixed $body = null,
        ?string $content_type = null,
        bool $stream = false,
        ?array $auth = null,
    ): Response {
        return $this->request(Methods::POST, $uri, $body, $content_type, $stream, auth: $auth);
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $query
     * @param list<Authentication>|null $auth Null inherits the client credentials. An empty list disables them.
     */
    public function request(
        Methods|string $method,
        string $uri,
        mixed $body = null,
        ?string $content_type = null,
        bool $stream = false,
        array $headers = [],
        array $query = [],
        ?array $auth = null,
    ): Response {
        $target = UriResolver::resolve($this->base, new Uri($uri));
        if ($query) {
            $params = $target->getQuery() . '&' . FormSerializer::query($query);
            $target = $target->withQuery(trim($params, '&'));
        }

        $defaults = $this->headers;
        if ($auth !== null) {
            unset($defaults['authorization']);
        }
        $headers = $headers ? array_change_key_case($headers) + $defaults : $defaults;
        if ($body !== null) {
            [$headers['content-type'], $body] = ContentType::encode(
                $content_type ?? $headers['content-type'] ?? $this->content_type ?? ContentType::JSON,
                $body,
            );
        }

        $request = new Request($method instanceof Methods ? $method->value : $method, $target, $headers, $body);
        foreach ($this->middleware as $transform) {
            $request = $transform($request);
        }

        $this->checkDestination($request);
        $http = $this->exchange->send($request, $stream, $auth ?? $this->auth);
        return new Response($http, $request->getMethod());
    }

    private function checkDestination(RequestInterface $request): void
    {
        $uri = $request->getUri();
        if ($uri->getUserInfo() !== '' || strcasecmp($request->getHeaderLine('Host'), $uri->getAuthority()) !== 0) {
            throw new InvalidArgumentException('The Host header must match the request destination without user info.');
        }
        foreach ($this->origins as $origin) {
            if (!UriComparator::isCrossOrigin($origin, $uri)) {
                return;
            }
        }
        throw new InvalidArgumentException('Use a separate client for a different origin.');
    }

    /** PSR-18 accepts a complete request. Do not apply credentials or encode the body again. */
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        return $this->transport->send($request);
    }
}
