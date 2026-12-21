<?php

declare(strict_types=1);

namespace SDKClient;

use GuzzleHttp\Psr7\MultipartStream;
use Psr\Http\Message\StreamInterface;
use SDKClient\Serializers\CsvSerializer;
use SDKClient\Serializers\FormSerializer;
use SDKClient\Serializers\JsonSerializer;
use SDKClient\Serializers\MultipartSerializer;
use SDKClient\Serializers\RawSerializer;
use SDKClient\Serializers\XmlSerializer;
use SDKClient\Serializers\YamlSerializer;
use SDKClient\Streaming\JsonLines;
use SDKClient\Streaming\JsonSequence;
use SDKClient\Streaming\ServerSentEvents;

final class ContentType
{
    private const array SERIALIZERS = [
        'application/json' => JsonSerializer::class,
        'application/xml' => XmlSerializer::class,
        'text/xml' => XmlSerializer::class,
        'application/yaml' => YamlSerializer::class,
        'application/x-yaml' => YamlSerializer::class,
        'text/yaml' => YamlSerializer::class,
        'text/csv' => CsvSerializer::class,
        'application/x-www-form-urlencoded' => FormSerializer::class,
        'multipart/form-data' => MultipartSerializer::class,
        'application/jsonl' => JsonLines::class,
        'application/ndjson' => JsonLines::class,
        'application/x-ndjson' => JsonLines::class,
        'application/json-seq' => JsonSequence::class,
        'text/event-stream' => ServerSentEvents::class,
    ];

    /** @return value-of<self::SERIALIZERS>|class-string<RawSerializer> */
    public static function resolve(string $contentType): string
    {
        $mime = strtolower(trim(explode(';', $contentType, 2)[0]));

        return self::SERIALIZERS[$mime] ?? match (true) {
            str_ends_with($mime, '+json') => JsonSerializer::class,
            str_ends_with($mime, '+xml') => XmlSerializer::class,
            str_ends_with($mime, '+yaml') => YamlSerializer::class,
            default => RawSerializer::class,
        };
    }

    /** @return array{string, string|StreamInterface} */
    public static function encode(string $contentType, mixed $data): array
    {
        $body = self::resolve($contentType)::serialize($data);
        if ($body instanceof MultipartStream) {
            $contentType = 'multipart/form-data; boundary=' . $body->getBoundary();
        }
        return [$contentType, $body];
    }
}
