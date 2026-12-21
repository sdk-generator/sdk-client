<?php

declare(strict_types=1);

namespace SDKClient\Streaming;

use Generator;
use Psr\Http\Message\StreamInterface;

final class JsonLines
{
    public static function serialize(mixed $data): StreamInterface
    {
        return Records::encodeJson($data);
    }

    /** @return Generator<int, mixed> */
    public static function deserialize(StreamInterface $body): Generator
    {
        return Records::decodeJson($body);
    }
}
