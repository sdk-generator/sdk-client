<?php

declare(strict_types=1);

namespace SDKClient\Serializers;

use Generator;
use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\StreamWrapper;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;
use stdClass;
use UnexpectedValueException;

final class CsvSerializer
{
    private const string SEPARATOR = ',';
    private const string ENCLOSURE = '"';
    private const string ESCAPE = '';
    private const string EOL = "\r\n";

    public static function serialize(mixed $data): StreamInterface
    {
        return Utils::streamFor(self::records($data));
    }

    /** @return Generator<int, stdClass> */
    public static function deserialize(StreamInterface $body): Generator
    {
        $input = self::input($body);
        try {
            $header = null;
            while (($row = \fgetcsv($input, null, self::SEPARATOR, self::ENCLOSURE, self::ESCAPE)) !== false) {
                if ($header === null) {
                    if (\count(\array_unique($row)) !== \count($row)) {
                        throw new UnexpectedValueException('CSV column names must be unique.');
                    }
                    $header = $row;
                } elseif ($row !== [null]) {
                    yield (object) \array_combine($header, $row);
                }
            }
        } finally {
            \fclose($input);
            $body->close();
        }
    }

    /** @return resource */
    private static function input(StreamInterface $body)
    {
        // fgetcsv must see the opening quote even when the BOM arrives in separate chunks.
        return StreamWrapper::getResource(new class ($body) implements StreamInterface {
            use StreamDecoratorTrait;

            private bool $first = true;

            public function __construct(private StreamInterface $stream) {}

            public function read($length): string
            {
                if ($this->first) {
                    $this->first = false;
                    $prefix = Utils::copyToString($this->stream, 3);
                    if ($prefix !== "\u{FEFF}") {
                        return $prefix;
                    }
                }

                return $this->stream->read($length);
            }
        });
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

            // fputcsv writes false as an empty cell. Replace it without changing referenced values.
            if ($falseFields = \array_keys($row, false, true)) {
                $row = \array_replace($row, \array_fill_keys($falseFields, 0));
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
        $length = \fputcsv($buffer, $row, self::SEPARATOR, self::ENCLOSURE, self::ESCAPE, self::EOL);
        if ($length === false || ($line = \stream_get_contents($buffer, $length, 0)) === false) {
            throw new \RuntimeException('Could not write CSV record.');
        }
        // A single empty field must remain distinct from a blank line.
        return $line === self::EOL ? '""' . $line : $line;
    }
}
