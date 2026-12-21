<?php

declare(strict_types=1);

namespace SDKClient\Tests;

use GuzzleHttp\Psr7\Response as HttpResponse;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use SDKClient\Response;

final class DownloadTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/download-' . bin2hex(random_bytes(12));
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    public function testOnlyRemainingBytesAreSavedAndExistingFilesArePreserved(): void
    {
        $response = new Response(new HttpResponse(body: "abc\0def"));
        $response->getBody()->read(3);
        $response->save($this->path);
        self::assertSame("\0def", file_get_contents($this->path));

        $this->expectException(RuntimeException::class);
        try {
            $response->save($this->path);
        } finally {
            self::assertSame("\0def", file_get_contents($this->path));
        }
    }

    public function testFailedDownloadLeavesThePathAvailableForRetry(): void
    {
        $body = $this->createMock(StreamInterface::class);
        $body->method('eof')->willReturn(false);
        $body->method('read')->willReturnOnConsecutiveCalls('partial', self::throwException(new RuntimeException('Disconnected')));
        $response = new Response(new HttpResponse(body: $body));
        $this->expectExceptionMessage('Disconnected');
        try {
            $response->save($this->path);
        } finally {
            self::assertFileDoesNotExist($this->path);
        }
    }
}
