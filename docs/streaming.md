# Streams and downloads

[Quick start](../README.md) · [Formats](formats.md) · [Transport](transport.md)

## Choose how to receive the body

With the built-in cURL transport, ordinary requests complete before returning. The response stream grows as bytes arrive. At **1 MiB** PHP moves the buffered bytes to a temporary file and continues writing there. A small response only uses the space it needs. Decoding a complete JSON document still requires memory for its text and PHP values.

Use `stream: true` to read records as they arrive or save a large download. This bypasses the buffered stream. The record limits below apply independently. An [injected PSR-18 client](transport.md) controls its own buffering.

By default, buffered calls request gzip or deflate and live calls request identity encoding. An explicit `Accept-Encoding` header overrides the default. After decoding a compressed response, the native transport removes the obsolete encoding and length headers.

## Read one record at a time

```php
$response = $client->get('events', stream: true);
foreach ($response->data() as $event) {
    echo $event->data, PHP_EOL;
}
```

With `stream: true`, the client returns after receiving the headers. The stream drives its own transfer as you read it. Call `$response->getBody()->close()` if you stop early. The total timeout includes the transfer. Use `timeout: 0` for an intentionally long-lived subscription.

JSON Lines and JSON Sequence readers limit records to 1 MiB. SSE limits individual lines and accumulated event data to 1 MiB. JSON Sequence can contain multiline records and yields at the next record separator or EOF.

For NDJSON, CSV, JSON Sequence and server-sent events, `data()` returns a generator. JSON, XML and YAML readers still need the complete document. A streamed response owns a separate connection, leaving the client free to make another request. A long-lived SSE feed needs a reconnect policy in the application.

```php
$response = $client->get('orders.ndjson', stream: true);

try {
    foreach ($response->data() as $order) {
        if ($order->id === 42) {
            break;
        }
    }
} finally {
    $response->getBody()->close();
}
```

## Download to a new file

```php
$response = $client->get('exports/42', stream: true);

if ($response->status() === 200) {
    $response->save('orders.csv');
} else {
    $error = $response->data();
}
```

`save()` copies the remaining bytes. It refuses to overwrite a file and removes its own partial file if copying fails. Use a new local path for each download. Timeouts and connection failures can occur while reading, after the headers have arrived.

## Choose a single consumer

- `data()` interprets the server's content type.
- `save($path)` writes the body without decoding its format.
- `getBody()` gives direct access to the PSR-7 stream.

A live stream is forward-only. Reading it before calling `save()` changes which bytes are saved.
