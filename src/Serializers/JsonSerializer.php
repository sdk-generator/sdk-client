<?php

declare(strict_types=1);

namespace SDKClient\Serializers;

use Psr\Http\Message\StreamInterface;

final class JsonSerializer
{
    public static function serialize(mixed $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR);
    }

    public static function deserialize(StreamInterface $body): mixed
    {
        return self::decode($body->getContents());
    }

    public static function decode(string $json): mixed
    {
        return json_decode($json, flags: JSON_THROW_ON_ERROR);
    }
}
