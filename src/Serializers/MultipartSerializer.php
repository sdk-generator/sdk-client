<?php

declare(strict_types=1);

namespace SDKClient\Serializers;

use GuzzleHttp\Psr7\MultipartStream;
use Psr\Http\Message\{StreamInterface, UploadedFileInterface};
use UnexpectedValueException;

final class MultipartSerializer
{
    public static function serialize(mixed $data): MultipartStream
    {
        $explicit = is_array($data) && array_is_list($data);
        $parts = $streams = [];
        foreach ($data as $field => $value) {
            $part = $explicit ? $value : ['name' => (string) $field, 'contents' => $value];
            if (!is_array($part) || !isset($part['name']) || !array_key_exists('contents', $part)) {
                throw new UnexpectedValueException('Expected multipart name and contents.');
            }
            self::append($parts, $streams, $part);
        }
        return new MultipartStream($parts);
    }

    /**
     * @param list<array<string, mixed>> $parts
     * @param array<int, true> $streams
     * @param array<string, mixed> $part
     */
    private static function append(array &$parts, array &$streams, array $part): void
    {
        $value = $part['contents'];
        $name = (string) $part['name'];
        $headers = array_change_key_case($part['headers'] ?? []);
        $mime = $headers['content-type'] ?? null;
        if ($value instanceof MultipartFile) {
            $value = $value->file;
        }
        if ($value instanceof UploadedFileInterface) {
            if ($value->getError() !== UPLOAD_ERR_OK) {
                throw new UnexpectedValueException('File upload failed.');
            }
            $provided = $value->getClientMediaType();
            if ($mime !== null && $provided !== null && strcasecmp($mime, $provided) !== 0) {
                throw new UnexpectedValueException('Upload media type conflicts with its declaration.');
            }
            $part['filename'] ??= $value->getClientFilename() ?? $name;
            if ($mime === null && $provided !== null) {
                $part['headers']['Content-Type'] = $provided;
            }
            $value = $value->getStream();
        } elseif ($mime !== null && \SDKClient\ContentType::resolve($mime) === JsonSerializer::class
            && (is_array($value) || $value instanceof \stdClass)) {
            $value = JsonSerializer::serialize($value);
        } elseif (is_array($value) || $value instanceof \stdClass) {
            foreach ($value as $key => $item) {
                $field = is_int($key) && is_array($value) ? $name : $name . '[' . $key . ']';
                self::append($parts, $streams, ['name' => $field, 'contents' => $item] + $part);
            }
            return;
        }

        foreach ([$name, $part['filename'] ?? null] as $label) {
            if ($label !== null && ($label === '' || preg_match('/[\x00-\x1f\x7f"\\\\]/', $label))) {
                throw new UnexpectedValueException('Invalid multipart name or filename.');
            }
        }
        foreach ($part['headers'] ?? [] as $key => $header) {
            if (preg_match('/[\x00-\x1f\x7f]/', $key . $header)) {
                throw new UnexpectedValueException('Invalid multipart header.');
            }
        }
        if ($value instanceof StreamInterface) {
            $id = spl_object_id($value);
            if (isset($streams[$id]) || !$value->isReadable()) {
                throw new UnexpectedValueException('Each multipart field needs its own readable stream.');
            }
            $streams[$id] = true;
            if ($value->isSeekable() && $value->tell() !== 0) {
                $value->rewind();
            }
        } elseif (is_bool($value)) {
            $value = FormSerializer::text($value);
        }
        $part['contents'] = $value;
        $parts[] = $part;
    }

    /** Hand back the MIME stream intact for callers that parse individual parts. */
    public static function deserialize(StreamInterface $body): StreamInterface
    {
        return $body;
    }
}
