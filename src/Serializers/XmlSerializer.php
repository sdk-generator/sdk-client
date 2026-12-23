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
        if (\is_string($data)) {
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

    public static function assertMappable(SimpleXMLElement $node): void
    {
        if ($node->getNamespaces(true)) {
            throw new UnexpectedValueException('XML namespaces need an explicit mapping.');
        }
    }

    public static function scalar(SimpleXMLElement $node, ?string $type): int|float|bool|string
    {
        if (\count($node->children()) || \count($node->attributes())) {
            throw new UnexpectedValueException("Expected XML text in {$node->getName()}");
        }
        $text = (string) $node;
        return match ($type) {
            'int' => \filter_var($text, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE),
            'float' => \filter_var($text, FILTER_VALIDATE_FLOAT, FILTER_NULL_ON_FAILURE),
            'bool' => match ($text) {
                'true', '1' => true,
                'false', '0' => false,
                default => null,
            },
            default => $text,
        } ?? throw new UnexpectedValueException("Invalid XML $type");
    }

    /** @return iterable<array-key, SimpleXMLElement> */
    public static function items(SimpleXMLElement $node, ?string &$wrapper = null): iterable
    {
        $wrapper = null;
        if (\count($node) > 1) {
            return $node;
        }
        if (!isset($node->item)) {
            return (string) $node !== '' || self::fieldCount($node) ? $node : [];
        }
        if (\count($node->item) !== self::fieldCount($node)) {
            throw new UnexpectedValueException('Ambiguous XML list');
        }
        $wrapper = 'item';
        return $node->item;
    }

    public static function fieldCount(SimpleXMLElement $node): int
    {
        if (\count($node->attributes()) || \trim((string) $node) !== '') {
            throw new UnexpectedValueException("Unmapped XML content in {$node->getName()}");
        }
        return \count($node->children());
    }

    /** @param array<array-key, mixed>|object $data */
    private static function append(SimpleXMLElement $parent, array|object $data): void
    {
        foreach ($data as $key => $value) {
            $name = \is_int($key) ? 'item' : $key;
            if (!\preg_match('/\A[\p{L}_][\p{L}\p{N}\p{M}._-]*\z/u', $name)) {
                throw new UnexpectedValueException("Invalid XML field name: $name");
            }
            $child = $parent->addChild($name);
            if (\is_array($value) || \is_object($value)) {
                self::append($child, $value);
            } else {
                $child[0] = $value === false ? '0' : (string) $value;
            }
        }
    }

    private static function requireXml(): void
    {
        if (!\class_exists(SimpleXMLElement::class)) {
            throw new LogicException('Enable ext-simplexml to use XML bodies.');
        }
    }
}
