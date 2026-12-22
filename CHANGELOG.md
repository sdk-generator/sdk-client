# Changelog

## Unreleased

- Route requests before applying credentials. Configure trusted origins, scalar hooks and [opt-in retries](docs/transport.md#routing-hooks-and-retries) for bodyless reads.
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
