<?php

declare(strict_types=1);

namespace SDKClient\Tests;

use GuzzleHttp\Psr7\Request;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SDKClient\Authentication\{ApiKey, Basic, Bearer, Credentials};

final class AuthenticationTest extends TestCase
{
    public function testKeysReplaceOnlyTheirOwnValues(): void
    {
        $original = new Request('GET', 'https://api.example.test/?tag=x&%6Bey=old&tag=y&key=other', [
            'X-Key' => 'old',
            'Cookie' => ['theme=dark; key=old', 'session=a=b; otherkey=x; key=other'],
        ]);
        $auth = [
            ApiKey::header('x-key', 'abc'),
            ApiKey::query('key', '%2B+a&b=c'),
            ApiKey::cookie('key', 'a;b c'),
        ];
        $request = (new Credentials($original, $auth))->signedRequest();
        self::assertEquals($request, (new Credentials($request, $auth))->signedRequest());

        self::assertSame(['abc'], $request->getHeader('X-Key'));
        self::assertSame('tag=x&tag=y&key=%252B%2Ba%26b%3Dc', $request->getUri()->getQuery());
        self::assertSame(['theme=dark; session=a=b; otherkey=x; key=a%3Bb%20c'], $request->getHeader('Cookie'));
        self::assertSame('old', $original->getHeaderLine('X-Key'));
        self::assertCount(2, $original->getHeader('Cookie'));
    }

    public function testCredentialsAreHiddenInDebugOutput(): void
    {
        $auth = [new Basic('user', 'sampleSecret'), new Bearer('sampleSecret'), ApiKey::header('X-Key', 'sampleSecret')];
        $dump = print_r($auth, true);
        self::assertStringNotContainsString('sampleSecret', $dump);
        self::assertStringNotContainsString(base64_encode('user:sampleSecret'), $dump);
    }

    public function testBasicRejectsAmbiguousUsername(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Basic('a:b', 'secret');
    }

    public function testBasicRejectsControlCharacters(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Basic('ana', "secret\n");
    }

    public function testEmptyBearerIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Bearer('');
    }

    public function testApiKeyRejectsLineBreaks(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ApiKey::header('X-Key', "abc\r\nOther: x");
    }
}
