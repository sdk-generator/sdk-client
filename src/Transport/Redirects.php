<?php

declare(strict_types=1);

namespace SDKClient\Transport;

use GuzzleHttp\Psr7\{Uri, UriResolver, Utils};
use InvalidArgumentException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final readonly class Redirects implements ResponseMiddleware
{
    /** @param list<string> $methods Methods allowed to repeat without changing to GET. */
    public function __construct(
        private int $max = 5,
        private array $methods = ['GET', 'HEAD', 'OPTIONS'],
    ) {
        if ($max < 0) {
            throw new InvalidArgumentException('Redirect limits cannot be negative.');
        }
    }

    public function after(
        RequestInterface $request,
        ResponseInterface $response,
        int $attempt,
        bool $tokenRejected,
    ): ?RequestInterface {
        $status = $response->getStatusCode();
        if ($attempt > $this->max || !in_array($status, [301, 302, 303, 307, 308], true)) {
            return null;
        }

        $locations = $response->getHeader('Location');
        if (count($locations) !== 1 || ($location = trim($locations[0])) === '') {
            return null;
        }
        $current = $request->getUri();
        try {
            $uri = UriResolver::resolve($current, new Uri($location))->withFragment('');
        } catch (InvalidArgumentException) {
            return null;
        }

        $method = $request->getMethod();
        $get = ($status === 303 && $method !== 'HEAD')
            || ($method === 'POST' && ($status === 301 || $status === 302));
        if (!$get && !in_array($method, $this->methods, true)) {
            return null;
        }
        if ((string) $uri === (string) $current->withFragment('') && (!$get || $method === 'GET')) {
            return null;
        }

        if (!$get) {
            return $request->withUri($uri);
        }

        return Utils::modifyRequest($request, [
            'uri' => $uri,
            'method' => 'GET',
            'body' => '',
            'remove_headers' => [
                'Content-Length', 'Content-Type', 'Content-Encoding', 'Content-Language',
                'Content-Location', 'Transfer-Encoding', 'Expect', 'Trailer', 'Content-Digest',
            ],
        ]);
    }
}
