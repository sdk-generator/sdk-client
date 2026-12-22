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
    public const string JSON = 'application/json';
    public const string XML = 'application/xml';
    public const string YAML = 'application/yaml';
    public const string CSV = 'text/csv';
    public const string FORM = 'application/x-www-form-urlencoded';
    public const string MULTIPART = 'multipart/form-data';
    public const string JSONL = 'application/jsonl';
    public const string NDJSON = 'application/ndjson';
    public const string JSON_SEQUENCE = 'application/json-seq';
    public const string SSE = 'text/event-stream';
    public const string TEXT = 'text/plain';
    public const string BINARY = 'application/octet-stream';

    private const array SERIALIZERS = [
        self::JSON => JsonSerializer::class,
        self::XML => XmlSerializer::class,
        'text/xml' => XmlSerializer::class,
        self::YAML => YamlSerializer::class,
        'application/x-yaml' => YamlSerializer::class,
        'text/yaml' => YamlSerializer::class,
        self::CSV => CsvSerializer::class,
        self::FORM => FormSerializer::class,
        self::MULTIPART => MultipartSerializer::class,
        self::JSONL => JsonLines::class,
        self::NDJSON => JsonLines::class,
        'application/x-ndjson' => JsonLines::class,
        self::JSON_SEQUENCE => JsonSequence::class,
        self::SSE => ServerSentEvents::class,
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
            $contentType = self::MULTIPART . '; boundary=' . $body->getBoundary();
        }
        return [$contentType, $body];
    }
}
