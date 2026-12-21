# Transport and middleware

[Quick start](../README.md) · [Formats](formats.md) · [Streaming](streaming.md)

## Configure each integration once

```php
use SDKClient\Client;

$production = new Client(
    base_uri: 'https://api.example.com/v1/',
    headers: ['Authorization' => 'Bearer ' . $token],
    timeout: 15,
    connect_timeout: 3,
);
$sandbox = new Client('https://sandbox.example.com/v1/');

$user = $production->get('users/42')->data();
$testUser = $sandbox->get('users/42')->data();
```

Relative paths follow the base URI. Keep a trailing slash on the base path to append a segment. A leading slash starts at the host root. Use a separate client for a different origin. Credentials set on one client stay on that client.

Use `request()` for methods such as PATCH and DELETE. For HEAD, read the status and headers directly. A HEAD response has no document to decode.

```php
$response = $production->request(
    'PATCH',
    'users/42',
    body: ['active' => true],
    headers: ['If-Match' => $etag],
);
```

## Handle HTTP and transport errors separately

An HTTP 422 or 503 is a response. Select the expected body by status first. Redirects are returned to the caller. The client does not retry or follow them automatically.

```php
use Psr\Http\Client\NetworkExceptionInterface;

try {
    $response = $production->get('users/42');
} catch (NetworkExceptionInterface $error) {
    // Let the caller decide when to retry.
    return null;
}

if ($response->status() === 422) {
    $problem = $response->data();
}
```

A request that cannot be sent can raise `RequestExceptionInterface`. Both request and network exceptions implement `ClientExceptionInterface`. Serialization and decoding can also fail independently, for example when the server labels malformed data as JSON.

## HTTP middleware

A transport can wrap another transport. This example adds a request identifier before sending and leaves the response stream untouched.

```php
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SDKClient\Transport\CurlTransport;
use SDKClient\Transport\Transport;

final readonly class RequestId implements Transport
{
    public function __construct(private Transport $next) {}

    public function send(RequestInterface $request, bool $stream = false): ResponseInterface
    {
        $request = $request->withHeader('X-Request-ID', bin2hex(random_bytes(16)));

        return $this->next->send($request, $stream);
    }
}

$client = new SDKClient\Client(
    base_uri: 'https://api.example.com',
    transport: new RequestId(new CurlTransport(timeout: 15)),
);
```

An injected transport owns its timeouts. Both the convenience methods and PSR-18 `sendRequest()` use the same transport. A complete PSR-7 request passed to `sendRequest()` retains its own URI, headers and body. The client uses `guzzlehttp/psr7` for message and stream primitives. Its HTTP engine is ext-curl.

## Use an existing PSR-7 request

```php
use GuzzleHttp\Psr7\Request;

$request = new Request('GET', 'https://api.example.com/v1/users/42');
$http = $production->sendRequest($request);

echo $http->getStatusCode();
```

Here `$http` is a PSR-7 response. Pass a complete, trusted request with its own destination and credentials. Use the higher-level methods when you want the base URI, defaults and format handling.
