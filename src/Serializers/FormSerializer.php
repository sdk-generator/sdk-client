<?php

declare(strict_types=1);

namespace SDKClient\Serializers;

use Psr\Http\Message\StreamInterface;
use stdClass;

final class FormSerializer
{
    public static function serialize(mixed $data): string
    {
        return self::encode($data, urlencode(...));
    }

    /** @param array<string, mixed> $data */
    public static function query(array $data): string
    {
        return self::encode($data, rawurlencode(...));
    }

    /**
     * @param array<array-key, mixed>|object $data
     * @param (callable(string): string) $escape
     */
    private static function encode(array|object $data, callable $escape): string
    {
        $pairs = [];
        foreach ($data as $name => $field) {
            $key = $escape((string) $name);
            foreach (is_iterable($field) ? $field : [$field] as $index => $value) {
                if ($value === null) {
                    continue;
                }
                $text = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
                $nameOnWire = is_string($index) ? $escape($name . '[' . $index . ']') : $key;
                $pairs[] = $nameOnWire . '=' . $escape($text);
            }
        }

        return implode('&', $pairs);
    }

    public static function deserialize(StreamInterface $body): stdClass
    {
        $fields = [];
        foreach (explode('&', $body->getContents()) as $pair) {
            if ($pair === '') {
                continue;
            }

            [$name, $encoded] = explode('=', $pair, 2) + [1 => ''];
            $key = urldecode($name);
            $value = urldecode($encoded);
            if (isset($fields[$key])) {
                $fields[$key] = (array) $fields[$key];
                $fields[$key][] = $value;
            } else {
                $fields[$key] = $value;
            }
        }

        return (object) $fields;
    }
}
