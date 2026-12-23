<?php

declare(strict_types=1);

namespace SDKClient\Serializers;

use Psr\Http\Message\UploadedFileInterface;

/** Keep a file intact until the serializer is selected. JSON would silently encode it as {}. */
final readonly class MultipartFile implements \JsonSerializable
{
    public function __construct(public UploadedFileInterface $file) {}

    public function jsonSerialize(): never
    {
        throw new \UnexpectedValueException('An uploaded file requires multipart/form-data.');
    }
}
