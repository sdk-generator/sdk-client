<?php

declare(strict_types=1);

namespace SDKClient\Streaming;

use Generator;
use Psr\Http\Message\StreamInterface;

final class JsonSequence
{
    private const string SEPARATOR = "\x1e";

    public static function serialize(mixed $data): StreamInterface
    {
        return Records::encodeJson($data, self::SEPARATOR);
    }

    /** @return Generator<int, mixed> */
    public static function deserialize(StreamInterface $body): Generator
    {
        // RFC 7464 permits line breaks inside a JSON text.
        return Records::decodeJson($body, self::SEPARATOR);
    }
}
