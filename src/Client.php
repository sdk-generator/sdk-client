<?php

declare(strict_types=1);

namespace SDKClient;

use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use InvalidArgumentException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use SDKClient\Authentication\{Authentication, Security};
use SDKClient\Serializers\FormSerializer;
use SDKClient\Transport\CurlTransport;
use SDKClient\Transport\Exchange;
use SDKClient\Transport\ResponseMiddleware;
use SDKClient\Transport\Retry;
use SDKClient\Transport\Transport;

final readonly class Client implements ClientInterface
{
    private UriInterface $base;
    private Transport $transport;
    private Exchange $exchange;

    /** @var list<callable(RequestInterface): RequestInterface> */
    private array $middleware;

    /** @var array<string, string> */
    private array $headers;

    /**
     * @param array<string, string> $headers
     * @param list<Authentication> $auth
     * @param list<ResponseMiddleware|(callable(RequestInterface): RequestInterface)> $middleware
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
        array $middleware = [],
        array $allowed_origins = [],
        ?Security $security = null,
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
        if ($retries < 0) {
            throw new InvalidArgumentException('Retries cannot be negative.');
        }

        $routes = $responses = [];
        foreach ($middleware as $item) {
            if ($item instanceof ResponseMiddleware) {
                if ($item instanceof Retry && $retries > 0) {
                    throw new InvalidArgumentException('Use either retries or Retry middleware.');
                }
                $responses[] = $item;
            } elseif (is_callable($item)) {
                $routes[] = $item;
            } else {
                throw new InvalidArgumentException('Expected a request callable or response middleware.');
            }
        }
        if ($retries > 0) {
            $responses[] = new Retry(attempts: $retries + 1);
        }
        $this->middleware = $routes;
        $this->headers = array_change_key_case($headers);
        $this->transport = $transport ?? new CurlTransport($timeout, $connect_timeout);
        $this->exchange = new Exchange($this->transport, $origins, $responses, $hooks, $security);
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
     * @param array<string, mixed>|string $query Fields or a query encoded by a parameter serializer.
     * @param list<array<string, list<string>>>|null $requirements Ordered combinations of named credentials.
     * @param list<Authentication>|null $auth Null inherits the client credentials. An empty list disables them.
     */
    public function request(
        Methods|string $method,
        string $uri,
        mixed $body = null,
        ?string $content_type = null,
        bool $stream = false,
        array $headers = [],
        array|string $query = [],
        ?array $auth = null,
        ?array $requirements = null,
    ): Response {
        $target = UriResolver::resolve($this->base, new Uri($uri));
        if ($query !== [] && $query !== '') {
            $params = $target->getQuery() . '&' . (is_string($query) ? $query : FormSerializer::query($query));
            $target = $target->withQuery(trim($params, '&'));
        }

        $defaults = $this->headers;
        if ($requirements !== null) {
            if ($auth !== null) {
                throw new InvalidArgumentException('Use either named requirements or explicit credentials.');
            }
            $auth = [];
        }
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

        return $this->exchange->send($request, $stream, $auth ?? $this->auth, $requirements);
    }

    /** PSR-18 accepts a complete request. Do not apply credentials or encode the body again. */
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        return $this->transport->send($request);
    }
}
