<?php

declare(strict_types=1);

namespace SDKClient\Tests;

use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Utils;
use InvalidArgumentException;
use JsonException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use SDKClient\Streaming\JsonLines;
use SDKClient\Streaming\JsonSequence;
use SDKClient\Streaming\ServerSentEvents;
use UnexpectedValueException;

final class StreamingTest extends TestCase
{
    public function testOutgoingRecordsAreLazyAndUseTheirOwnDelimiters(): void
    {
        $started = false;
        $values = (static function () use (&$started): \Generator {
            $started = true;
            yield (object) ['id' => 1];
            yield false;
        })();
        $stream = JsonLines::serialize($values);
        self::assertFalse($started);
        self::assertSame("{\"id\":1}\nfalse\n", $stream->getContents());
        self::assertTrue($started);
        self::assertSame("\x1e1\n\x1e2\n", JsonSequence::serialize([1, 2])->getContents());
    }

    public function testSendingServerSentEventsIsUnsupported(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ServerSentEvents::serialize([]);
    }

    public function testFirstRecordArrivesBeforeTheNextNetworkChunk(): void
    {
        $reads = 0;
        $body = new PumpStream(static function () use (&$reads): string {
            if (++$reads > 1) {
                self::fail('Read past the first completed record');
            }
            return "{\"name\":\"Torá\"}\r";
        });

        $items = JsonLines::deserialize($body);
        self::assertSame(0, $reads);
        self::assertSame('Torá', $items->current()->name);
        unset($items);
        self::assertTrue($body->eof());
    }

    public function testLinesMayCrossChunkBoundariesAndEndWithoutANewline(): void
    {
        $body = Utils::streamFor("1\r\n\n" . str_repeat(' ', 8190) . "true\rnull");
        self::assertSame([1, true, null], iterator_to_array(JsonLines::deserialize($body)));
        self::assertFalse($body->isReadable());
    }

    public function testSequencesAllowMultilineJsonAndRepeatedSeparators(): void
    {
        $body = Utils::streamFor("\x1e{\n\"id\": 4\n}\n\x1e\x1e[2,3]");
        self::assertEquals([(object) ['id' => 4], [2, 3]], iterator_to_array(JsonSequence::deserialize($body)));
    }

    public function testServerSentEventsAcrossSplitLineEndings(): void
    {
        $parts = ["\xEF\xBB\xBFid: 42\r", "\n:ping\revent: news\nretry: 500\ndata: a\r",
            "\ndata:  b\r\n\r\nid: bad\0id\nretry: invalid\ndata\n\ndata: unfinished"];
        $body = new PumpStream(static function () use (&$parts): ?string {
            return array_shift($parts);
        });

        self::assertEquals([
            (object) ['data' => "a\n b", 'event' => 'news', 'id' => '42', 'retry' => 500],
            (object) ['data' => '', 'event' => 'message', 'id' => '42', 'retry' => null],
        ], iterator_to_array(ServerSentEvents::deserialize($body)));
    }

    public function testInvalidJsonFailsOnlyWhenReachedAndClosesTheStream(): void
    {
        $body = Utils::streamFor("1\nnot json\n");
        $items = JsonLines::deserialize($body);
        self::assertSame(1, $items->current());
        $this->expectException(JsonException::class);
        try {
            $items->next();
        } finally {
            self::assertFalse($body->isReadable());
        }
    }

    public function testStalledStreamIsNotAnEndOfFile(): void
    {
        $body = $this->createMock(StreamInterface::class);
        $body->method('eof')->willReturn(false);
        $body->method('read')->willReturn('');
        $body->expects(self::once())->method('close');
        $this->expectException(UnexpectedValueException::class);
        JsonLines::deserialize($body)->current();
    }

    public function testOversizedRecordWithTerminatorIsRejected(): void
    {
        $body = Utils::streamFor(str_repeat(' ', 1_048_577) . "\n");
        $this->expectException(UnexpectedValueException::class);
        JsonLines::deserialize($body)->current();
    }

    public function testMultilineEventCannotExceedTheRecordLimit(): void
    {
        $line = 'data: ' . str_repeat('a', 524_288) . "\n";
        $body = Utils::streamFor($line . $line . "\n");
        $this->expectException(UnexpectedValueException::class);
        ServerSentEvents::deserialize($body)->current();
    }
}
