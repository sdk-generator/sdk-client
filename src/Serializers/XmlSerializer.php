<?php

declare(strict_types=1);

namespace SDKClient\Serializers;

use LogicException;
use Psr\Http\Message\StreamInterface;
use SimpleXMLElement;
use UnexpectedValueException;

final class XmlSerializer
{
    public static function serialize(mixed $data): string
    {
        if (is_string($data)) {
            return $data;
        }

        self::requireXml();
        if (!$data instanceof SimpleXMLElement) {
            $root = new SimpleXMLElement('<root/>');
            self::append($root, $data);
            $data = $root;
        }

        return $data->asXML() ?: throw new UnexpectedValueException('Cannot encode XML.');
    }

    public static function deserialize(StreamInterface $body): SimpleXMLElement
    {
        self::requireXml();
        return new SimpleXMLElement($body->getContents(), LIBXML_NONET | LIBXML_NOCDATA);
    }

    /** @param array<array-key, mixed>|object $data */
    private static function append(SimpleXMLElement $parent, array|object $data): void
    {
        foreach ($data as $key => $value) {
            $name = is_int($key) ? 'item' : $key;
            if (!preg_match('/\A[\p{L}_][\p{L}\p{N}\p{M}._-]*\z/u', $name)) {
                throw new UnexpectedValueException("Invalid XML field name: $name");
            }
            $child = $parent->addChild($name);
            if (is_array($value) || is_object($value)) {
                self::append($child, $value);
            } else {
                $child[0] = (string) $value;
            }
        }
    }

    private static function requireXml(): void
    {
        if (!class_exists(SimpleXMLElement::class)) {
            throw new LogicException('Enable ext-simplexml to use XML bodies.');
        }
    }
}
