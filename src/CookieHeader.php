<?php

declare(strict_types=1);

namespace SDKClient;

use SensitiveParameter;

final class CookieHeader
{
    /** Replace matching names without changing unrelated pairs or their order. */
    public static function merge(#[SensitiveParameter] string $existing, #[SensitiveParameter] string $overrides): string
    {
        if ($existing === '') {
            return $overrides;
        }

        $names = [];
        foreach (explode(';', $overrides) as $pair) {
            $names[self::name($pair)] = true;
        }

        $cookies = [];
        foreach (explode(';', $existing) as $pair) {
            $pair = trim($pair);
            if ($pair !== '' && !isset($names[self::name($pair)])) {
                $cookies[] = $pair;
            }
        }
        $cookies[] = $overrides;
        return implode('; ', $cookies);
    }

    private static function name(#[SensitiveParameter] string $pair): string
    {
        return trim(explode('=', $pair, 2)[0]);
    }
}
