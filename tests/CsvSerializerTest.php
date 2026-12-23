<?php

declare(strict_types=1);

namespace SDKClient\Tests;

use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;
use SDKClient\Serializers\CsvSerializer;
use UnexpectedValueException;

final class CsvSerializerTest extends TestCase
{
    public function testRoundTripQuotesCommasAndMultilineFields(): void
    {
        $first = ['name' => 'Torá, "Klaus"', 'note' => "one\r\ntwo"];
        $second = (object) ['name' => 'Ana', 'note' => ''];
        $csv = CsvSerializer::serialize([$first, $second])->getContents();

        self::assertSame("name,note\r\n\"Torá, \"\"Klaus\"\"\",\"one\r\ntwo\"\r\nAna,\r\n", $csv);
        $rows = \iterator_to_array(CsvSerializer::deserialize(Utils::streamFor($csv)));
        self::assertSame($first, (array) $rows[0]);
        self::assertEquals($second, $rows[1]);
    }

    public function testRoundTripKeepsEmptyFieldsAndBooleansDistinct(): void
    {
        $records = [['value' => ''], ['value' => false], ['value' => true], ['value' => '0']];
        $csv = CsvSerializer::serialize($records)->getContents();

        self::assertSame("value\r\n\"\"\r\n0\r\n1\r\n0\r\n", $csv);
        $rows = \iterator_to_array(CsvSerializer::deserialize(Utils::streamFor($csv)));
        self::assertSame(['', '0', '1', '0'], \array_column($rows, 'value'));
    }

    public function testRoundTripKeepsFalseBesideAnEmptyField(): void
    {
        $active = false;
        $stream = CsvSerializer::serialize([['active' => &$active, 'note' => '']]);
        $rows = \iterator_to_array(CsvSerializer::deserialize($stream));

        self::assertSame(['active' => '0', 'note' => ''], (array) $rows[0]);
        self::assertFalse($active);
    }

    public function testRoundTripSkipsOnlyTheLeadingBomBeforeAQuotedHeader(): void
    {
        $record = ['last,name' => "\u{FEFF}Smith", 'id' => '007'];
        $csv = "\u{FEFF}" . CsvSerializer::serialize([$record])->getContents();
        $body = Utils::streamFor($csv);
        $chunks = FnStream::decorate($body, [
            'isSeekable' => static fn (): bool => false,
            'read' => static fn (int $length): string => $body->read(1),
        ]);

        $rows = \iterator_to_array(CsvSerializer::deserialize($chunks));
        self::assertSame($record, (array) $rows[0]);
    }

    public function testRoundTripKeepsTheOrderOfSeveralReferencedBooleans(): void
    {
        $flag = false;
        $record = ['a' => &$flag, 'b' => true, 'c' => '', 'd' => &$flag];
        $rows = CsvSerializer::deserialize(CsvSerializer::serialize([$record]));

        self::assertSame(['a' => '0', 'b' => '1', 'c' => '', 'd' => '0'], (array) $rows->current());
        self::assertFalse($flag);
    }

    public function testFirstRowDoesNotWaitForAnotherChunk(): void
    {
        $body = Utils::streamFor("\"full\nname\"\r\nAna\r\n");
        $chunks = FnStream::decorate($body, [
            'isSeekable' => static fn (): bool => false,
            'eof' => static fn (): bool => false,
            'read' => static fn (int $length): string => $body->eof()
                ? self::fail('Read beyond the first complete row')
                : $body->read($length),
        ]);

        $rows = CsvSerializer::deserialize($chunks);
        self::assertSame('Ana', $rows->current()->{"full\nname"});
        unset($rows);
        self::assertFalse($body->isReadable());
    }

    public function testBomCannotHideADuplicateColumnName(): void
    {
        $this->expectException(UnexpectedValueException::class);
        CsvSerializer::deserialize(Utils::streamFor("\u{FEFF}id,id\n1,2\n"))->current();
    }

    public function testBlankLinesAreStillSkipped(): void
    {
        $rows = CsvSerializer::deserialize(Utils::streamFor("value\n\n\"\"\n\n0\n"));
        self::assertSame(['', '0'], \array_column(\iterator_to_array($rows), 'value'));
    }

    public function testReadsFirstRecordBeforeTheEndOfTheBody(): void
    {
        $body = Utils::streamFor("name\nAna\n" . \str_repeat("David\n", 5000));
        $rows = CsvSerializer::deserialize($body);

        self::assertSame('Ana', $rows->current()->name);
        self::assertFalse($body->eof());
        unset($rows);
        self::assertFalse($body->isReadable());
    }

    public function testStreamsTheUploadWithoutCollectingTheRows(): void
    {
        $rows = (static function () {
            yield ['name' => 'Ana'];
            yield ['name' => 'David'];
            throw new \LogicException('The entire collection was read.');
        })();

        self::assertSame("name\r\nAna\r\n", CsvSerializer::serialize($rows)->read(11));
    }

    public function testRejectsColumnChangesThatWouldCorruptTheResult(): void
    {
        $body = CsvSerializer::serialize([['name' => 'Ana'], ['email' => 'a@example.com']]);
        $this->expectException(UnexpectedValueException::class);
        $body->getContents();
    }
}
