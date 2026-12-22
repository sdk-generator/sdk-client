<?php

declare(strict_types=1);

namespace SDKClient\Transport;

use DateTimeImmutable;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final readonly class Retry implements ResponseMiddleware
{
    private const string HTTP_DATE_FORMAT = 'D, d M Y H:i:s \G\M\T';

    /**
     * @param list<int> $statuses
     * @param list<string> $methods Only opt into replaying a write if the operation permits it.
     */
    public function __construct(
        private int $attempts = 3,
        private array $statuses = [429, 503],
        private array $methods = ['GET', 'HEAD', 'OPTIONS'],
        private int $maxDelay = 30,
        private ?int $delay = null,
        private bool $renewToken = true,
        private bool $replayBody = false,
        private bool $networkErrors = false,
    ) {
        if ($attempts < 1 || $maxDelay < 0 || ($delay !== null && $delay < 0)) {
            throw new \InvalidArgumentException('Use at least one attempt and non-negative retry delays.');
        }
    }

    public function after(
        RequestInterface $request,
        ?ResponseInterface $response,
        int $attempt,
        bool $tokenRejected,
    ): ?int {
        if ($attempt >= $this->attempts) {
            return null;
        }
        $status = $response?->getStatusCode();
        $eligible = match ($status) {
            null => $this->networkErrors,
            401 => $this->renewToken && $tokenRejected,
            default => in_array($status, $this->statuses, true),
        };

        if (!$eligible || !in_array($request->getMethod(), $this->methods, true)) {
            return null;
        }
        if (!$this->replayBody && $request->getBody()->getSize() !== 0) {
            return null;
        }
        if ($tokenRejected) {
            return 0;
        }

        $seconds = $response?->hasHeader('Retry-After')
            ? self::retryAfter(trim($response->getHeaderLine('Retry-After')))
            : ($this->delay ?? ($response === null ? 0 : null));

        return $seconds !== null && $seconds <= $this->maxDelay ? $seconds : null;
    }

    private static function retryAfter(string $value): ?int
    {
        if ($value === '') {
            return null;
        }
        if (preg_match('/^[0-9]+$/D', $value)) {
            $seconds = (int) $value;
        } else {
            $date = DateTimeImmutable::createFromFormat(self::HTTP_DATE_FORMAT, $value, new \DateTimeZone('GMT'));
            if (!$date || $date->format(self::HTTP_DATE_FORMAT) !== $value) {
                return null;
            }
            $seconds = max(0, $date->getTimestamp() - time());
        }

        return $seconds;
    }
}
