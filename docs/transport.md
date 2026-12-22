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

Relative paths follow the base URI. Keep a trailing slash on the base path to append a segment. A leading slash starts at the host root. By default the client accepts only its own origin. Use separate clients for separate accounts or resource servers.

Use `request()` for methods such as PATCH and DELETE. For HEAD, read the status and headers directly. A HEAD response has no document to decode.

```php
$response = $production->request(
    'PATCH',
    'users/42',
    body: ['active' => true],
    headers: ['If-Match' => $etag],
);
```

## Authentication

The development version supports `Basic`, `Bearer` and `ApiKey`. In 0.1.0, use the explicit headers shown above. Send credentials over HTTPS.

```php
use SDKClient\Authentication\{ApiKey, Basic, Bearer};

$client = new Client(
    base_uri: 'https://api.example.com/',
    auth: [new Bearer($token), ApiKey::header('X-Tenant-Key', $tenantKey)],
);

$client->get('users/42');
$client->get('status', auth: []);
$client->post('import', $data, auth: [new Basic($username, $password)]);
```

- Omit `auth` to inherit the client credentials. An explicit list replaces them for one call. Choose at most one Authorization scheme. You can combine it with API keys.
- Use `auth: []` to skip the configured credentials and the default `Authorization` header. Other manually supplied headers, cookies and URI parameters remain in place. Configure keys through `auth` if a public endpoint must omit them.
- Use `ApiKey::header('X-API-Key', $key)`, `ApiKey::cookie('session', $key)` or `ApiKey::query('api_key', $key)` as the API requires. Pass raw values. Each key replaces existing entries with the same name in its location. Query strings may appear in logs.
- `Bearer` accepts a token string or an `SDKClient\Authentication\OAuth2\TokenProvider`. It calls `accessToken()` on each authenticated request. The provider owns token lifetime and renewal. A rejected token can be discarded even when retries are off.
- Request middleware runs before managed authentication. The built-in transport adds credentials directly to cURL. A custom transport receives the complete authenticated request. The PSR-18 `sendRequest()` method bypasses SDK configuration.

## OAuth2 client credentials

Use this grant for a server acting on its own behalf. The development version includes a provider for the [client credentials grant](https://www.rfc-editor.org/rfc/rfc6749#section-4.4).

```php
use SDKClient\Authentication\Bearer;
use SDKClient\Authentication\OAuth2\ClientCredentials;
use SDKClient\Client;

$tokens = new ClientCredentials(
    tokenUrl: 'https://auth.example.com/oauth/token',
    clientId: $clientId,
    clientSecret: $clientSecret,
    scopes: ['users.read'],
);

$api = new Client(
    base_uri: 'https://api.example.com/',
    auth: [new Bearer($tokens)],
);

$api->get('status', auth: []);
$api->get('users/1');
$api->get('users/2');
```

The public call skips authentication. The first private call requests a token through a separate SDK Client. The token endpoint receives HTTP Basic credentials and a form with `grant_type=client_credentials` and the optional scopes. Use `secretInBody: true` only if the endpoint requires form credentials instead. Supply an HTTPS token URL. Local HTTP is allowed for loopback tests.

Reuse the provider for the same credentials, scopes and resource server. It keeps one token in memory, renewing it with a new grant up to 30 seconds before expiry, capped at 10% of the lifetime. Without `expires_in`, it obtains a token for each call. Call `$tokens->invalidate()` to discard the current token. The next authenticated call obtains another one.

An unsuccessful token request stops the API call. The provider expects a 200 response with a Bearer access token. If the server returns a scope list, it must include the requested scopes. An OAuth2 response error raises `SDKClient\Exceptions\OAuth2Exception`. A [Bearer invalid_token challenge](https://www.rfc-editor.org/rfc/rfc6750.html#section-3.1) on an HTTP 401 tells the provider which token was rejected. A late rejection of token A leaves a newer token B in place. Looking up the token again to process the rejection would risk renewing it prematurely.

For a custom `TokenProvider`, implement `accessToken(): string` and `invalidate(#[\SensitiveParameter] ?string $rejected = null): bool`. Return true when a token was removed. With a shared cache, compare and remove atomically. Passing no argument explicitly clears the current token.

`ClientCredentials` accepts two optional callbacks. `onTokenAcquired(?int $ttl)` receives the lifetime in seconds on the first grant and each renewal, or null if omitted. `onInvalidate()` runs when a cached token is explicitly cleared or rejected. Cache hits and ordinary expiry emit neither event.

## Routing, hooks and retries

Available in the development version. A regional endpoint can receive this client's credentials only after you explicitly trust its origin.

```php
use Psr\Http\Message\RequestInterface;
use SDKClient\Authentication\Bearer;
use SDKClient\{Client, Hooks};

$api = new Client(
    base_uri: 'https://api.example.com',
    auth: [new Bearer($tokens)],
    allowed_origins: ['https://eu.example.com'],
    middleware: [
        static fn(RequestInterface $request): RequestInterface =>
            $request->withUri($request->getUri()->withHost('eu.example.com')),
    ],
    retries: 1,
    hooks: new Hooks(
        onRetry: static function (int $status, int $attempt, int $seconds): void {
            error_log("HTTP $status. Attempt $attempt in $seconds seconds.");
        },
    ),
);

$response = $api->get('/users/42');
```

The client applies request middleware once in order, then checks the final scheme, host, port and Host header before acquiring tokens. Only add HTTPS origins intended to receive **all** credentials configured for this client. Each retry starts from the same prepared request. Explicit headers, query values and the body are already visible to request middleware.

| Hook | Arguments | When |
| --- | --- | --- |
| `beforeSend` | method, attempt | Before each attempt, starting at 1 |
| `afterResponse` | HTTP status, attempt | On each response, including one about to be retried |
| `onRetry` | HTTP status, next attempt, delay in seconds | After closing the discarded body |
| `onError` | exception class name, attempt | When authentication or transport throws during the attempt |

Hooks receive scalars. Keep callbacks short and handle their own failures. Exceptions from a callback propagate. Errors while reading an already returned stream belong to the caller.

`retries` counts additional attempts and defaults to zero. Only GET, HEAD and OPTIONS with a known empty body are eligible.

- On the first attempt, a 401 with `Bearer error="invalid_token"` permits one replay with a provider. The next attempt obtains the token. A static token, Basic credentials or a different challenge cannot trigger this replay.
- A 429 or 503 requires a valid `Retry-After` delay in seconds or an IMF-fixdate. A delay over 30 seconds returns the response immediately.
- POST and other writes return the original response even if the token was invalidated. Network failures, redirects and partial stream reads never trigger an automatic replay.

PSR-18 `sendRequest()` passes the supplied message directly to the chosen transport, bypassing routing, credentials, hooks and retries.

## Handle HTTP and transport errors separately

An HTTP 422 or 503 is a response. Select the expected body by status first. Redirects are returned to the caller. Automatic retries are opt-in for the [cases above](#routing-hooks-and-retries).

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

## Credential-safe diagnostics

The development version adds `logContext()` and restricted debug output. The 0.1.0 release does not provide these protections.

### What gets printed

PHP calls `__debugInfo()` for `print_r()` and `var_dump()` of these SDK objects. Each object selects the fields it exposes. A custom API key header is covered without registering its name. Printing these summaries does not read or rewind a stream.

| SDK object | Fields in its debug summary |
| --- | --- |
| `ClientException`, `NetworkException`, `RequestException`, `OAuth2Exception` | Exception class and numeric code |
| `Client` | Transport class |
| `Response` | HTTP status |
| `ClientCredentials` | Whether a token is cached |
| Live cURL response stream | Current position |

### What to send to a logger

Use a fixed event name and the array returned by `$error->logContext()`. For example, a network timeout with cURL code 28 produces the following context.

```json
{"type":"SDKClient\\Exceptions\\NetworkException","code":28}
```

This also works for a failed token exchange. The context excludes the exception message, previous exceptions, trace, URL, headers and body. It does not depend on PHP hiding function arguments. [See the logging example](../README.md#keep-credentials-out-of-support-tickets).

### Where the protection ends

- The built-in cURL transport keeps managed credentials out of the PSR-7 request in [PSR-18](https://www.php-fig.org/psr/psr-18/) `getRequest()` and live streams. Explicit credentials in request headers, cookies, URLs and bodies (including `secretInBody`) remain in that request. Treat raw PSR-7 messages and `$response->http` as sensitive.
- A custom transport, including a transport decorator, is trusted with the signed request. Its exceptions may retain those credentials. For metrics, record an operation name, a status code and elapsed time. Avoid passing the request, response or exception object to a logger.
- Exception strings, explicit messages and traces, `var_export()`, serialization and third-party exception reporters can access other data. Review automatic exception reporting separately, including any handler that catches a rethrown exception.
- A key in the query string can appear in server and proxy access logs. Prefer a header if the API allows it.

See the [OWASP logging guidance](https://cheatsheetseries.owasp.org/cheatsheets/Logging_Cheat_Sheet.html#data-to-exclude) for application-wide controls.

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
