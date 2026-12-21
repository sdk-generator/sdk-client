# Changelog

## 0.1.0 · 2026-12-21

First public release of SDK Client for PHP 8.4 and later.

- Use a native cURL transport through a PSR-18 client or the `get()`, `post()` and `request()` methods.
- Send JSON, XML, YAML, forms, multipart data, CSV, JSON records and binary bodies. Read responses according to their own content type.
- Process CSV, NDJSON, JSON Sequence and server-sent events progressively. Save downloads to a new file.
- Wrap a transport to add middleware to both the high-level and PSR-18 methods.

See the [installation guide](README.md) and [format reference](docs/formats.md).
