<?php

declare(strict_types=1);

namespace SDKClient\Serializers;

use GuzzleHttp\Psr7\MultipartStream;
use Psr\Http\Message\StreamInterface;

final class MultipartSerializer
{
    public static function serialize(mixed $data): MultipartStream
    {
        if (is_array($data) && array_is_list($data)) {
            return new MultipartStream($data);
        }

        $parts = [];
        foreach ($data as $name => $contents) {
            $parts[] = ['name' => $name, 'contents' => $contents];
        }
        return new MultipartStream($parts);
    }

    /** Hand back the MIME stream intact for callers that parse individual parts. */
    public static function deserialize(StreamInterface $body): StreamInterface
    {
        return $body;
    }
}
