<?php

declare(strict_types=1);

namespace SDKClient\Transport;

use GuzzleHttp\Psr7\{Request, UriComparator};
use InvalidArgumentException;
use Psr\Http\Message\{RequestInterface, ResponseInterface, UriInterface};
use Psr\Http\Client\NetworkExceptionInterface;
use SDKClient\Authentication\{Authentication, Credentials, Security};
use SDKClient\{Hooks, Response};

/** @internal Executes a prepared SDK request. Raw PSR-18 messages bypass this layer. */
final readonly class Exchange
{
    /**
     * @param list<UriInterface> $origins
     * @param list<ResponseMiddleware> $middleware
     */
    public function __construct(
        private Transport $transport,
        private array $origins,
        private array $middleware,
        private ?Hooks $hooks,
        private ?Security $security = null,
    ) {}

    private function accepts(RequestInterface $request): bool
    {
        $uri = $request->getUri();
        if ($uri->getUserInfo() !== '' || strcasecmp($request->getHeaderLine('Host'), $uri->getAuthority()) !== 0) {
            return false;
        }
        foreach ($this->origins as $origin) {
            if (!UriComparator::isCrossOrigin($origin, $uri)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<int, int> $used */
    private function followUp(
        RequestInterface $request,
        ?ResponseInterface $response,
        bool $rejected,
        array &$used,
    ): RequestInterface|int|null {
        foreach ($this->middleware as $i => $policy) {
            if ($response === null && !$policy instanceof Retry) {
                continue;
            }
            $attempt = ($used[$i] ?? 0) + 1;
            $next = $policy->after($request, $response, $attempt, $rejected);
            if ($next !== null) {
                $used[$i] = $attempt;
                return $next;
            }
        }
        return null;
    }

    /**
     * @param list<Authentication> $auth
     * @param list<array<string, list<string>>>|null $requirements
     */
    public function send(RequestInterface $request, bool $stream, array $auth, ?array $requirements = null): Response
    {
        if (!$this->accepts($request)) {
            throw new InvalidArgumentException('Expected a trusted destination with a matching Host and no user info.');
        }

        if (!$auth && !$requirements && !$this->hooks && !$this->middleware) {
            return new Response($this->transport->send($request, $stream), $request->getMethod());
        }

        $used = [];
        $renewed = false;
        for ($attempt = 1; ; ++$attempt) {
            $failure = $response = null;
            $this->hooks?->beforeSend?->__invoke($request->getMethod(), $attempt);
            try {
                $credentials = $requirements
                    ? ($this->security ?? new Security())->credentials($request, $requirements)
                    : ($auth ? new Credentials($request, $auth) : null);
                try {
                    $response = $this->transport instanceof CurlTransport
                        ? $this->transport->send($request, $stream, $credentials)
                        : $this->transport->send($credentials?->signedRequest() ?? $request, $stream);
                } catch (NetworkExceptionInterface $error) {
                    $failure = $error;
                }

                $status = $response?->getStatusCode() ?? 0;
                $rejected = $response && $status === 401 && $credentials?->rejected($response);
                if ($failure) {
                    $this->hooks?->onError?->__invoke($failure::class, $attempt);
                } else {
                    $this->hooks?->afterResponse?->__invoke($status, $attempt);
                }
                $next = $this->middleware ? $this->followUp($request, $response, $rejected && !$renewed, $used) : null;
                if ($next === null) {
                    break;
                }

                if (is_int($next)) {
                    if ($next < 0) {
                        throw new InvalidArgumentException('A retry delay cannot be negative.');
                    }
                    $renewed = $renewed || $rejected;
                    $body = $request->getBody();
                } else {
                    if (!$this->accepts($next)) {
                        break;
                    }
                    if (UriComparator::isCrossOrigin($request->getUri(), $next->getUri())) {
                        if ($next->getUri()->getScheme() !== 'https' || $next->getBody()->getSize() !== 0) {
                            break;
                        }
                        // A server-directed change of origin never carries the caller's headers or credentials.
                        $auth = [];
                        $requirements = null;
                        $next = new Request($next->getMethod(), $next->getUri());
                    }
                    $body = $next->getBody();
                }

                if ($body->getSize() !== 0) {
                    if (!$body->isSeekable()) {
                        break;
                    }
                    $body->rewind();
                }
            } catch (\Throwable $error) {
                $response?->getBody()->close();
                $this->hooks?->onError?->__invoke($error::class, $attempt);
                throw $error;
            }

            $response?->getBody()->close();
            if (is_int($next)) {
                $this->hooks?->onRetry?->__invoke($status, $attempt + 1, $next);
                if ($next > 0) {
                    sleep($next);
                }
            } else {
                $request = $next;
                $this->hooks?->onRedirect?->__invoke($status, $attempt + 1, $request->getMethod());
            }
        }

        if ($failure) {
            throw $failure;
        }
        return new Response($response, $request->getMethod());
    }
}
