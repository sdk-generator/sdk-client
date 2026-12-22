# SDK Client

[![CI](https://github.com/sdk-generator/sdk-client/actions/workflows/ci.yml/badge.svg)](https://github.com/sdk-generator/sdk-client/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/sdk-generator/sdk-client)](https://packagist.org/packages/sdk-generator/sdk-client)
[![License](https://img.shields.io/badge/license-MIT-146b5d)](LICENSE)

**Send XML. Get a PDF or a JSON error from the same endpoint.**

SDK Client is a standalone PHP 8.4+ HTTP client built on native cURL. Choose the request format for each call. The response carries its own `Content-Type`, and you decide when to read, stream or save the body.

[Formats](docs/formats.md) · [Streaming and files](docs/streaming.md) · [Authentication](docs/transport.md#authentication) · [OAuth2](docs/transport.md#oauth2-client-credentials) · [Middleware and PSR-18](docs/transport.md) · [Performance](docs/performance.md)

## Install

```bash
composer require sdk-generator/sdk-client
```

Requires PHP 8.4+ and `ext-curl`. Enable `ext-simplexml` to build or read XML objects. Install `symfony/yaml` for YAML. You can use SDK Client independently of any SDK or generator.

## Make a request

```php
use SDKClient\Client;

require 'vendor/autoload.php';

$client = new Client(
    base_uri: 'https://api.example.com/v1/',
    headers: ['Accept' => 'application/json'],
    timeout: 30,
    connect_timeout: 10,
);

$response = $client->post('users', ['name' => 'Ana']);
$user = $response->data();
```

Keep the trailing slash on `/v1/` to resolve `users` as `/v1/users`. Each client owns its headers, timeouts and connections. Reuse it for calls to the same API.

## Keep credentials out of support tickets

**New in the development version.** If a user lookup times out, a developer can share the exception’s debug output with support without copying the customer’s Bearer token into a ticket.

`print_r()` and `var_dump()` show just the exception class and numeric code for SDK Client’s transport and OAuth2 exceptions. Send those same two fields to your logger with `logContext()`.

```php
use SDKClient\Exceptions\{ClientException, OAuth2Exception};

try {
    $response = $client->get('users/42');
} catch (ClientException|OAuth2Exception $error) {
    $logger->warning('User lookup failed', $error->logContext());
    return null;
}
```

With the built-in cURL transport, request middleware and `ClientException::getRequest()` see the request before managed credentials are added. Explicit secrets in your own headers, URL or body remain visible. [See which diagnostics are protected and what middleware can read](docs/transport.md#credential-safe-diagnostics).

## Let each response speak for itself

An invoicing service takes an XML order. On success it sends a PDF. On a validation error it sends a problem document as JSON.

```php
$response = $client->request(
    'POST',
    'invoices',
    body: ['order' => 42],
    content_type: 'application/xml',
    stream: true,
    headers: ['Accept' => 'application/pdf, application/problem+json'],
);

if ($response->status() === 200) {
    $response->save('invoice.pdf');
} elseif ($response->status() === 422) {
    $problem = $response->data();
}
```

By default you receive the first response, including redirects and errors. The development branch adds [configurable redirects and retries](docs/transport.md#routing-hooks-and-retries) to the high-level methods. Transport failures throw PSR-18 client exceptions. The original PSR-7 response is available as `$response->http`.

Read a body once. `data()` decodes from the current stream position and keeps no copy. `getBody()` returns the PSR-7 stream. `save()` copies the remaining bytes into a new file and refuses to overwrite an existing file. Statuses 204, 205 and 304 return null from `data()`.

## Process a feed as it arrives

```php
$feed = $client->get('orders.ndjson', stream: true);

foreach ($feed->data() as $order) {
    echo $order->id, PHP_EOL;
}
```

Read CSV, NDJSON, JSON Lines, JSON Sequence or server-sent events one record at a time. Use [streaming and downloads](docs/streaming.md) for early termination and long-lived subscriptions.

## Pick the right tool for the job

| You need to | Use |
| --- | --- |
| Send JSON, XML, YAML, forms, multipart, CSV or binary data | [Request formats](docs/formats.md) |
| Save a file or process a live response | [Response streams](docs/streaming.md) |
| Log a transport or OAuth2 failure | [Credential-safe diagnostics](docs/transport.md#credential-safe-diagnostics) |
| Route requests and observe safe retries (development version) | [Routing, hooks and retries](docs/transport.md#routing-hooks-and-retries) |
| Configure middleware or use SDK Client as a PSR-18 client | [Transport and middleware](docs/transport.md) |
| Compare startup, CPU, peak memory and downloads with Guzzle | [Measurements and limitations](docs/performance.md) |

The HTTP engine uses `ext-curl` directly. The package uses `guzzlehttp/psr7` for messages and streams. It does not require the Guzzle HTTP client.

## Development

```bash
composer install
composer test
composer analyse
```

The tests use local fixtures, including an HTTP server that keeps a feed open while another request completes.

[Changelog](CHANGELOG.md) · [MIT license](LICENSE)
