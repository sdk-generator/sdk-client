# Transport and middleware

[Quick start](../README.md) · [Formats](formats.md) · [Streaming](streaming.md)

## Configure each integration once

```php
use SDKClient\Authentication\Bearer;
use SDKClient\Client;

$production = new Client(
    base_uri: 'https://api.example.com/v1/',
    auth: [new Bearer($token)],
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

Use `Basic`, `Bearer` or `ApiKey` to let the client apply credentials over HTTPS.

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

## Named credentials for an operation

Use named credentials when endpoints accept different schemes. The example prefers a Bearer token with the required scope and allows an API key as an alternative.

```php
use SDKClient\Authentication\{ApiKey, Bearer, Security};
use SDKClient\{Client, Methods};

$api = new Client(
    'https://api.example.com',
    security: new Security([
        'oauth' => new Bearer($tokens),
        'key' => ApiKey::header('X-Api-Key', $apiKey),
    ]),
);

$api->request(Methods::GET, '/orders', requirements: [
    ['oauth' => ['orders.read']],
    ['key' => []],
]);
```

Each entry is an alternative, in order. Put both names in the same entry to require both. The client selects credentials before each attempt. A provider failure propagates to the caller. A server rejection does not trigger a fallback to another scheme. An empty set permits an anonymous request. Use either `requirements` or `auth` per request.

`requirements` describes which scopes an operation needs. Configure the scopes to request on the provider itself. A `ScopeAwareTokenProvider` can report granted scopes. When those are unknown, the server decides. Supply concrete scopes for the account and resource, including any project identifier. Use one token provider per credential set and audience.

For mutual TLS, add `new \SDKClient\Authentication\ClientCertificate($pem, $privateKey, $password)` to the credentials on an HTTPS client. The private key can be in the same PEM file. Use the native cURL transport. A custom transport must configure its own TLS identity. To trust a private CA, supply `new \SDKClient\Transport\CurlTransport(caFile: $caFile)`. Keep peer verification enabled.

## OAuth2 client credentials

Use the [client credentials grant](https://www.rfc-editor.org/rfc/rfc6749#section-4.4) for a server acting on its own behalf.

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

Reuse the provider for the same credentials, scopes and resource server. It keeps one token in memory, renewing it with a new grant up to 30 seconds before expiry, capped at 10% of the lifetime by default. Set `renewBefore` to a non-negative number of seconds to replace that margin. Zero renews at expiry. A margin at least as long as the token lifetime disables reuse. Without `expires_in`, it obtains a token for each call. Call `$tokens->invalidate()` to discard the current token. The next authenticated call obtains another one.

An unsuccessful token request stops the API call. The provider expects a 200 response with a Bearer access token. If the server returns a scope list, it must include the requested scopes. An OAuth2 response error raises `SDKClient\Exceptions\OAuth2Exception`. A [Bearer invalid_token challenge](https://www.rfc-editor.org/rfc/rfc6750.html#section-3.1) on an HTTP 401 tells the provider which token was rejected. A late rejection of token A leaves a newer token B in place. Looking up the token again to process the rejection would risk renewing it prematurely.

For a custom `TokenProvider`, implement `accessToken(): string` and `invalidate(#[\SensitiveParameter] ?string $rejected = null): bool`. Return true when a token was removed. With a shared cache, compare and remove atomically. Passing no argument explicitly clears the current token.

`ClientCredentials` accepts two optional callbacks. `onTokenAcquired(?int $ttl)` receives the lifetime in seconds on the first grant and each renewal, or null if omitted. `onInvalidate()` runs when a cached token is explicitly cleared or rejected. Cache hits and ordinary expiry emit neither event.

## Routing, hooks and retries

A regional endpoint can receive this client's credentials only after you explicitly trust its origin.

```php
use Psr\Http\Message\RequestInterface;
use SDKClient\Authentication\Bearer;
use SDKClient\{Client, Hooks};
use SDKClient\Transport\{Redirects, Retry};

$api = new Client(
    base_uri: 'https://api.example.com',
    auth: [new Bearer($tokens)],
    allowed_origins: ['https://eu.example.com'],
    middleware: [
        static fn(RequestInterface $request): RequestInterface =>
            $request->withUri($request->getUri()->withHost('eu.example.com')),
        new Redirects(max: 5),
        new Retry(attempts: 3),
    ],
    hooks: new Hooks(
        onRetry: static function (int $status, int $attempt, int $seconds): void {
            error_log("HTTP $status. Attempt $attempt in $seconds seconds.");
        },
    ),
);

$response = $api->get('/users/42');
```

The client applies request middleware once in order, then checks the final scheme, host, port and Host header before acquiring tokens. Only add HTTPS origins intended to receive **all** credentials configured for this client. A retry reuses the prepared request for the current destination. Explicit headers, query values and the body are already visible to request middleware.

| Hook | Arguments | When |
| --- | --- | --- |
| `beforeSend` | method, attempt | Before each attempt, starting at 1 |
| `afterResponse` | HTTP status, attempt | On each response, including one about to be retried |
| `onRetry` | HTTP status, next attempt, delay in seconds | After closing the discarded body |
| `onRedirect` | HTTP status, next attempt, next method | After accepting a redirect and closing the discarded body |
| `onError` | exception class name, attempt | When authentication, transport or response processing throws during an attempt |

Hooks receive scalars. Keep callbacks short and handle their own failures. Exceptions from a callback propagate. Errors while reading an already returned stream belong to the caller.

Both policies are opt-in. The default client returns the first response. After a response, the client consults policies in declaration order until one requests another attempt. Only `Retry` receives transport network failures. Each policy has its own counter for the current call. A redirect therefore leaves the retry budget intact.

### Redirects

`Redirects(max: 5)` follows up to five 301, 302, 303, 307 or 308 responses with one usable Location. A POST becomes a bodyless GET on 301 or 302. A 303 selects GET except for HEAD. For redirects that preserve the method, the default allowlist is GET, HEAD and OPTIONS. Add a method to `methods` only if replay is safe for that API. A non-empty body must be seekable to be sent again.

A redirect to another origin requires an explicitly trusted HTTPS destination and an empty body. The client discards the original headers, cookies and managed credentials for the rest of the chain, including a return to the original host. A declined redirect returns its response with the stream intact. The policy cannot sanitize data embedded in a server-provided Location.

### Retries

`Retry(attempts: 3)` allows up to two retries. The shorthand `retries: 2` has the same effect. Choose one. By default only GET, HEAD and OPTIONS with a known empty body qualify.

- A 401 with `Bearer error="invalid_token"` allows one renewal replay with a provider. Set `renewToken: false` to skip this replay. The rejected token is still invalidated even if a POST cannot be replayed.
- A 429 or 503 requires a valid `Retry-After` delay in seconds or an HTTP date. A delay over `maxDelay` (30 seconds by default) returns the response. `delay` applies only when the header is absent.
- Customize `statuses` and `methods` for the API. Replaying a non-empty body also requires `replayBody: true` and a seekable stream. Confirm the operation permits a replay before enabling writes. Network retries are off by default. With `new Retry(networkErrors: true)`, a transport `NetworkExceptionInterface` uses the same attempt limit and replay checks. `onError` receives the failure first. `onRetry` receives status `0` when there is no response. A failure while the caller reads a returned stream cannot be retried by this policy.

A custom `SDKClient\Transport\ResponseMiddleware::after($request, $response, $attempt, $tokenRejected)` can return a follow-up PSR-7 request, an integer delay in seconds or `null` to pass. Check the method and impose a finite limit using `$attempt`, which starts at 1. Treat the response as sensitive and leave its stream unread. Managed credentials have yet to be added to the request seen by the policy. Explicit headers, URLs and bodies remain visible.

PSR-18 `sendRequest()` passes the supplied message directly to the chosen transport, bypassing routing, credentials, hooks, redirects and retries.

## Handle HTTP and transport errors separately

An HTTP 422 or 503 is a response. Select the expected body by status first. By default, the client returns redirects to the caller. Automatic retries are opt-in for the [cases above](#routing-hooks-and-retries).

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

Use `logContext()` when reporting a transport or OAuth2 error. Version 0.2 introduces this method and limits debug output for the objects below.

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

Wrap an existing PSR-18 client with `new \SDKClient\Transport\Psr18Transport($psrClient)`. The injected client controls buffering, redirects and timeouts. Disable its automatic redirects when using SDK Client routing policies to avoid forwarding credentials outside the configured origins. Both the convenience methods and PSR-18 `sendRequest()` use the same transport. A complete PSR-7 request passed to `sendRequest()` retains its own URI, headers and body. The client uses `guzzlehttp/psr7` for message and stream primitives. Its HTTP engine is ext-curl.

## Use an existing PSR-7 request

```php
use GuzzleHttp\Psr7\Request;

$request = new Request('GET', 'https://api.example.com/v1/users/42');
$http = $production->sendRequest($request);

echo $http->getStatusCode();
```

Here `$http` is a PSR-7 response. Pass a complete, trusted request with its own destination and credentials. Use the higher-level methods when you want the base URI, defaults and format handling.
