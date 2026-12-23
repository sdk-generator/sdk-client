<?php

declare(strict_types=1);

namespace SDKClient\Serializers;

use Psr\Http\Message\StreamInterface;
use stdClass;
use UnexpectedValueException;

final class FormSerializer
{
    public static function serialize(mixed $data): string
    {
        return self::encode($data, urlencode(...));
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string> $csv Fields whose items are separated by a literal comma.
     */
    public static function query(array $data, array $csv = []): string
    {
        return self::encode($data, rawurlencode(...), $csv);
    }

    /**
     * Encode query and path items separately so commas inside values remain data.
     * An empty list has no expansion, unlike a list with one empty string.
     */
    public static function csv(mixed $values): ?string
    {
        if (!is_iterable($values)) {
            throw new UnexpectedValueException('Expected an iterable CSV parameter.');
        }
        $items = [];
        foreach ($values as $key => $value) {
            if (!is_int($key)) {
                throw new UnexpectedValueException('A comma-separated parameter requires a list.');
            }
            $items[] = rawurlencode(self::text($value));
        }
        return $items ? implode(',', $items) : null;
    }

    /** Render a single HTTP parameter before escaping it for its location. */
    public static function text(mixed $value): string
    {
        if ($value instanceof \BackedEnum) {
            $value = $value->value;
        }
        if (is_float($value) && !is_finite($value)) {
            throw new UnexpectedValueException('Expected a finite HTTP parameter.');
        }
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value), $value instanceof \Stringable && !is_iterable($value) => (string) $value,
            default => throw new UnexpectedValueException('Expected a scalar HTTP parameter.'),
        };
    }

    /**
     * @param array<array-key, mixed>|object $data
     * @param (callable(string): string) $escape
     * @param list<string> $csv
     */
    private static function encode(array|object $data, callable $escape, array $csv = []): string
    {
        $pairs = [];
        self::append($pairs, $data, $escape, $data, csv: $csv);
        return implode('&', $pairs);
    }

    /**
     * @param list<string> $pairs
     * @param array<array-key, mixed>|object $data
     * @param (callable(string): string) $escape
     * @param array<array-key, mixed>|object $root Original fields for checking expanded names.
     * @param list<string> $csv
     */
    private static function append(
        array &$pairs,
        array|object $data,
        callable $escape,
        array|object $root,
        ?string $parent = null,
        array $csv = [],
    ): void {
        foreach ($data as $index => $value) {
            if ($value === null) {
                continue;
            }

            if ($csv && in_array((string) $index, $csv, true)) {
                $items = self::csv($value);
                if ($items !== null) {
                    $pairs[] = $escape((string) $index) . '=' . $items;
                }
                continue;
            }

            $nested = $value instanceof stdClass || is_iterable($value);
            $key = $parent === null ? (string) $index : $parent;
            if ($parent !== null && ($data instanceof stdClass || is_string($index) || $nested)) {
                if (is_string($index) && ($index === '' || strpbrk($index, '[]') !== false)) {
                    throw new UnexpectedValueException('Nested field names must be non-empty and contain no brackets.');
                }
                $key .= '[' . $index . ']';
                $collision = is_array($root) || $root instanceof \ArrayAccess
                    ? isset($root[$key])
                    : isset($root->$key);
                if ($collision) {
                    throw new UnexpectedValueException("Expanded field $key collides with a top-level field.");
                }
            }
            if ($nested) {
                self::append($pairs, $value, $escape, $root, $key);
                continue;
            }
            $pairs[] = $escape($key) . '=' . $escape(self::text($value));
        }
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
