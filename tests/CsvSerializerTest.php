<?php

declare(strict_types=1);

namespace SDKClient\Tests;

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
