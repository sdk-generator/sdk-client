<?php

declare(strict_types=1);

namespace SDKClient\Streaming;

use Generator;
use GuzzleHttp\Psr7\Utils;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use SDKClient\Serializers\JsonSerializer;
use UnexpectedValueException;

/** @internal */
final class Records
{
    public static function encodeJson(mixed $data, string $prefix = ''): StreamInterface
    {
        if (!is_iterable($data)) {
            throw new InvalidArgumentException('A JSON record stream requires an iterable.');
        }

        return Utils::streamFor((static function () use ($data, $prefix): Generator {
            foreach ($data as $item) {
                yield $prefix . JsonSerializer::serialize($item) . "\n";
            }
        })());
    }

    /** @return Generator<int, mixed> */
    public static function decodeJson(StreamInterface $body, string $separators = "\r\n"): Generator
    {
        foreach (self::read($body, $separators) as $record) {
            if (trim($record, " \t\r\n") !== '') {
                yield JsonSerializer::decode($record);
            }
        }
    }

    /** @return Generator<int, string> */
    public static function read(StreamInterface $body, string $separators = "\r\n"): Generator
    {
        $record = '';
        $afterCR = false;
        try {
            $seekable = $body->isSeekable();
            while (true) {
                // A network read can wait for the full length. Ask only for bytes already buffered or one byte.
                $size = $seekable ? 8192 : max(1, min(8192, (int) $body->getMetadata('unread_bytes')));
                $chunk = $body->read($size);
                if ($chunk === '') {
                    if ($body->eof()) {
                        break;
                    }
                    throw new UnexpectedValueException('The response stream stalled before reaching EOF.');
                }

                $length = strlen($chunk);
                for ($offset = 0; $offset < $length;) {
                    // Dispatch on CR immediately, even when the LF arrives in a later chunk.
                    if ($afterCR && $chunk[$offset] === "\n") {
                        ++$offset;
                    }
                    $count = strcspn($chunk, $separators, $offset);
                    $record .= substr($chunk, $offset, $count);
                    self::checkSize($record);
                    $offset += $count;
                    $afterCR = ($chunk[$offset] ?? null) === "\r";
                    if ($offset < $length) {
                        ++$offset;
                        yield $record;
                        $record = '';
                    }
                }
            }

            if ($record !== '') {
                yield $record;
            }
        } finally {
            $body->close();
        }
    }

    public static function checkSize(string $record): void
    {
        if (strlen($record) > 1_048_576) {
            throw new UnexpectedValueException('A streamed record exceeds 1 MiB.');
        }
    }
}
