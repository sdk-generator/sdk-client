<?php

declare(strict_types=1);

namespace SDKClient\Streaming;

use Generator;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;

final class ServerSentEvents
{
    public static function serialize(mixed $data): never
    {
        throw new InvalidArgumentException('Server-sent events are a response format.');
    }

    /** @return Generator<int, object{data: string, event: string, id: ?string, retry: ?int}> */
    public static function deserialize(StreamInterface $body): Generator
    {
        $event = '';
        $data = $id = $retry = null;
        foreach (Records::read($body) as $index => $line) {
            if ($index === 0 && str_starts_with($line, "\xEF\xBB\xBF")) {
                $line = substr($line, 3);
            }
            if ($line === '') {
                if ($data !== null) {
                    yield (object) [
                        'data' => $data,
                        'event' => $event === '' ? 'message' : $event,
                        'id' => $id,
                        'retry' => $retry,
                    ];
                }
                $event = '';
                $data = $retry = null;
                continue;
            }

            [$field, $value] = explode(':', $line, 2) + [1 => ''];
            if (str_starts_with($value, ' ')) {
                $value = substr($value, 1);
            }
            switch ($field) {
                case 'data':
                    $data .= ($data === null ? '' : "\n") . $value;
                    Records::checkSize($data);
                    break;
                case 'event':
                    $event = $value;
                    break;
                case 'id':
                    if (!str_contains($value, "\0")) {
                        $id = $value;
                    }
                    break;
                case 'retry':
                    if ($value !== '' && strspn($value, '0123456789') === strlen($value)) {
                        $retry = (int) $value;
                    }
                    break;
            }
        }
    }
}
