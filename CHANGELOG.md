# Changelog

## Unreleased

- Reject ambiguous nested keys and collisions with explicit fields when building queries and URL-encoded forms. Keep repeated flat names and indexed objects distinct.

- Select named credentials and OAuth2 scopes per operation. Support client certificates on the native HTTPS transport and an injected PSR-18 client through `Psr18Transport`.
- Support opt-in network retries within the HTTP retry budget, pre-encoded streams, repeated file fields and structured JSON parts in multipart requests.

- Configure [redirects and retries](docs/transport.md#routing-hooks-and-retries) independently. Observe redirects through `onRedirect` and choose the OAuth2 renewal margin with `renewBefore`.
- Preserve nested map keys in queries and forms. Replace cookies by name when applying an API key.
- Route requests before applying credentials and restrict them to trusted origins. Raw PSR-18 messages bypass SDK policies.
- Apply managed credentials in native cURL options. Keep the original PSR-7 request for streams and failures. Custom transports receive signed messages.
- Invalidate only the rejected OAuth2 token and observe grants and invalidations without passing secrets to callbacks. The development `TokenProvider::invalidate()` now accepts an optional rejected token and returns `bool`.
- Add `logContext()` for transport and OAuth2 exceptions. Limit `print_r()` and `var_dump()` of SDK exceptions, clients, responses, live cURL streams and client credentials providers to [diagnostic summaries](docs/transport.md#credential-safe-diagnostics).
- Obtain OAuth2 client credentials tokens on demand, reuse them per provider and request a new grant before expiry.
- Configure Basic, Bearer and API keys in headers, query parameters or cookies. Override or omit credentials per call. Bearer also accepts a token provider.
- Use `SDKClient\Methods` or a string in `Client::request()`. Existing calls with custom HTTP methods keep working.
- Use `SDKClient\ContentType` constants for common media types. Custom MIME strings still work.

## 0.1.0 · 2026-12-21

First public release of SDK Client for PHP 8.4 and later.

- Use a native cURL transport through a PSR-18 client or the `get()`, `post()` and `request()` methods.
- Send JSON, XML, YAML, forms, multipart data, CSV, JSON records and binary bodies. Read responses according to their own content type.
- Process CSV, NDJSON, JSON Sequence and server-sent events progressively. Save downloads to a new file.
- Wrap a transport to add middleware to both the high-level and PSR-18 methods.

See the [installation guide](README.md) and [format reference](docs/formats.md).
