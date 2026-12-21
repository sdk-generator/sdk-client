<?php

declare(strict_types=1);

namespace SDKClient\Serializers;

use LogicException;
use Psr\Http\Message\StreamInterface;
use Symfony\Component\Yaml\Yaml;

final class YamlSerializer
{
    public static function serialize(mixed $data): string
    {
        self::requireYaml();
        return Yaml::dump($data, flags: Yaml::DUMP_OBJECT_AS_MAP | Yaml::DUMP_EXCEPTION_ON_INVALID_TYPE);
    }

    public static function deserialize(StreamInterface $body): mixed
    {
        self::requireYaml();
        return Yaml::parse($body->getContents(), Yaml::PARSE_OBJECT_FOR_MAP | Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
    }

    private static function requireYaml(): void
    {
        if (!class_exists(Yaml::class)) {
            throw new LogicException('Install symfony/yaml to use YAML bodies.');
        }
    }
}
