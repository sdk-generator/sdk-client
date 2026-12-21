<?php

declare(strict_types=1);

namespace SDKClient\Serializers;

use Generator;
use GuzzleHttp\Psr7\StreamWrapper;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;
use stdClass;
use UnexpectedValueException;

final class CsvSerializer
{
    public static function serialize(mixed $data): StreamInterface
    {
        return Utils::streamFor(self::records($data));
    }

    /** @return Generator<int, stdClass> */
    public static function deserialize(StreamInterface $body): Generator
    {
        $input = StreamWrapper::getResource($body);
        try {
            $header = \fgetcsv($input, escape: '');
            if ($header === false) {
                return;
            }
            if (\count(\array_unique($header)) !== \count($header)) {
                throw new UnexpectedValueException('CSV column names must be unique.');
            }

            while (($row = \fgetcsv($input, escape: '')) !== false) {
                if ($row !== [null]) {
                    yield (object) \array_combine($header, $row);
                }
            }
        } finally {
            \fclose($input);
            $body->close();
        }
    }

    /**
     * @param iterable<array<array-key, mixed>|object> $rows
     * @return Generator<int, string>
     */
    private static function records(iterable $rows): Generator
    {
        $buffer = Utils::tryFopen('php://memory', 'w+');
        $header = null;
        foreach ($rows as $record) {
            $row = \is_array($record) ? $record : \get_object_vars($record);
            $columns = \array_keys($row);
            if ($header === null) {
                $header = $columns;
                yield self::line($buffer, $header);
            } elseif ($columns !== $header) {
                throw new UnexpectedValueException('CSV rows must have the same columns in the same order.');
            }
            yield self::line($buffer, $row);
        }
    }

    /**
     * @param resource $buffer
     * @param array<array-key, mixed> $row
     */
    private static function line($buffer, array $row): string
    {
        // Read only the bytes just written, even when the previous row was longer.
        \rewind($buffer);
        $length = \fputcsv($buffer, $row, escape: '', eol: "\r\n");
        if ($length === false || ($line = \stream_get_contents($buffer, $length, 0)) === false) {
            throw new \RuntimeException('Could not write CSV record.');
        }
        return $line;
    }
}
