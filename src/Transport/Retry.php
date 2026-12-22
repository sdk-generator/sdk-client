<?php

declare(strict_types=1);

namespace SDKClient\Transport;

use DateTimeImmutable;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/** @internal A null delay keeps the original response. */
final class Retry
{
    private const int MAX_WAIT_SECONDS = 30;
    private const string HTTP_DATE_FORMAT = 'D, d M Y H:i:s \G\M\T';

    public static function delay(RequestInterface $request, ResponseInterface $response, bool $renew): ?int
    {
        if (!$renew && !in_array($response->getStatusCode(), [429, 503], true)) {
            return null;
        }
        if (!in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true) || $request->getBody()->getSize() !== 0) {
            return null;
        }

        return $renew ? 0 : self::retryAfter(trim($response->getHeaderLine('Retry-After')));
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

        return $seconds <= self::MAX_WAIT_SECONDS ? $seconds : null;
    }
}
