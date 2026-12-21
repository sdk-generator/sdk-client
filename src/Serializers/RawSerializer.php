<?php

declare(strict_types=1);

namespace SDKClient\Serializers;

use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

final class RawSerializer
{
    public static function serialize(mixed $data): string|StreamInterface
    {
        return is_string($data) ? $data : Utils::streamFor($data);
    }

    public static function deserialize(StreamInterface $body): string
    {
        return $body->getContents();
    }
}
