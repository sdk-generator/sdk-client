<?php

declare(strict_types=1);

namespace SDKClient;

use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriComparator;
use GuzzleHttp\Psr7\UriResolver;
use InvalidArgumentException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SDKClient\Serializers\FormSerializer;
use SDKClient\Transport\CurlTransport;
use SDKClient\Transport\Transport;

final readonly class Client implements ClientInterface
{
    private Uri $base;
    private Transport $transport;

    /** @var array<string, string> */
    private array $headers;

    /** @param array<string, string> $headers */
    public function __construct(
        string $base_uri,
        private string $content_type = 'application/json',
        float $timeout = 30,
        array $headers = [],
        float $connect_timeout = 10,
        ?Transport $transport = null,
    ) {
        $this->base = new Uri($base_uri);
        if (!in_array($this->base->getScheme(), ['http', 'https'], true) || $this->base->getHost() === '') {
            throw new InvalidArgumentException('An absolute HTTP or HTTPS base URI is required.');
        }

        $this->headers = array_change_key_case($headers);
        $this->transport = $transport ?? new CurlTransport($timeout, $connect_timeout);
    }

    /** @param array<string, mixed> $query */
    public function get(string $uri, array $query = [], bool $stream = false): Response
    {
        return $this->request('GET', $uri, query: $query, stream: $stream);
    }

    public function post(string $uri, mixed $body = null, ?string $content_type = null, bool $stream = false): Response
    {
        return $this->request('POST', $uri, $body, $content_type, $stream);
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $query
     */
    public function request(
        string $method,
        string $uri,
        mixed $body = null,
        ?string $content_type = null,
        bool $stream = false,
        array $headers = [],
        array $query = [],
    ): Response {
        $target = UriResolver::resolve($this->base, new Uri($uri));
        if (UriComparator::isCrossOrigin($this->base, $target)) {
            throw new InvalidArgumentException('Use a separate client for a different origin.');
        }
        if ($query) {
            $params = $target->getQuery() . '&' . FormSerializer::query($query);
            $target = $target->withQuery(trim($params, '&'));
        }

        $headers = $headers ? array_change_key_case($headers) + $this->headers : $this->headers;
        if ($body !== null) {
            [$headers['content-type'], $body] = ContentType::encode(
                $content_type ?? $headers['content-type'] ?? $this->content_type,
                $body,
            );
        }

        $request = new Request($method, $target, $headers, $body);
        return new Response($this->transport->send($request, $stream));
    }

    /** PSR-18 accepts a complete request. Do not apply credentials or encode the body again. */
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        return $this->transport->send($request);
    }
}
