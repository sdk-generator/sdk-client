# Sending and reading bodies

[Quick start](../README.md) · [Streaming](streaming.md) · [Transport](transport.md)

The default request format is JSON. Set `content_type` on the client or override it for one call. A null body omits the request body. Use `request()` for any HTTP verb and for per-call headers.

Use `Methods` for standard HTTP methods and `ContentType` for common media types. You can also pass strings such as `'PROPFIND'` or `'application/vnd.example+json'`.

```php
use SDKClient\{ContentType, Methods};

$response = $client->request(
    Methods::POST,
    'invoices',
    body: ['order' => 42],
    content_type: ContentType::XML,
    stream: true,
    headers: ['Accept' => 'application/pdf, application/problem+json'],
);

if ($response->status() === 200) {
    $response->save('invoice.pdf');
} elseif ($response->status() === 422) {
    $problem = $response->data();
}
```

`content_type` on a call takes precedence over a `Content-Type` header, then the client's default applies. A per-call header overrides the same client header without changing later requests. `Accept` tells the server which types you want. The actual response header determines what `data()` reads.

## Format reference

Check `$response->allowsBody` to distinguish a response without a body from a JSON `null`. `data()` returns `null` without decoding HEAD, informational responses (1xx), successful CONNECT, 204, 205 and 304.

| Format | Send | Receive with `data()` |
| --- | --- | --- |
| JSON and `+json` | PHP values | Objects as stdClass, lists as arrays |
| YAML and `+yaml` | Scalars, arrays and stdClass | Mappings as stdClass, requires symfony/yaml |
| XML and `+xml` | XML string, SimpleXMLElement or fields under `<root>` | SimpleXMLElement, requires ext-simplexml |
| CSV | Iterable of rows with the same columns | Generator of objects using the first row as headers |
| URL-encoded form | Fields and repeated values | Object with arrays for repeated names |
| Multipart form | Fields or an ordered list of parts | Original MIME stream |
| NDJSON / JSON Lines / JSON Sequence | Iterable of records | Generator of decoded values |
| Server-sent events | Receive only | Generator of events with data, event, id and retry |
| Other media types | Strings, resources or PSR-7 streams | Remaining bytes as a string |

Media type parameters such as `charset` do not affect format lookup. This version does not transcode character sets. Use UTF-8 for JSON. XML input retains its native structure, including attributes and namespaces.

If the response has no recognized content type, `data()` returns the remaining bytes. For a large file use [save()](streaming.md) instead. A server can label HTML as JSON. In that case `data()` raises a `JsonException`. Read the raw stream first if you need to keep the original bytes for diagnostics.

If your application declares several representations, `ContentType::select($header, $types)` returns the matching entry from your list. It prefers an exact MIME type, then a suffix pattern such as `application/*+json`, a type wildcard and finally `*/*`. An absent header selects the first entry. An unmatched header raises `UnexpectedValueException`. This selection does not override the decoder used by `data()`.

## XML

Enable `ext-simplexml` to build or parse XML objects. An existing XML document can be sent as a string without conversion. For a simple document the client wraps the fields in `<root>`. Numeric keys produce `<item>` elements. Booleans become `1` and `0`.

```php
$response = $client->post('orders', ['reference' => 'A & B'], 'application/xml');
// <root><reference>A &amp; B</reference></root>
```

Use plain element names for fields, starting with a letter or underscore. For attributes, namespace prefixes or a specific root, supply an XML string or a `SimpleXMLElement`. The response reader returns a `SimpleXMLElement` so the caller can access attributes and namespaces directly.

## YAML

```bash
composer require symfony/yaml
```

The YAML reader and writer use Symfony YAML. Use scalars, arrays and `stdClass` for portable mappings. Convert domain objects to plain data first. Mappings on input become objects, so the receiving code can use property access.

```php
$result = $client->post('config', [
    'retry' => ['limit' => 3],
], 'application/yaml');

if ($result->status() === 200) {
    $config = $result->data();
}
```

## Forms and uploads

```php
$client->get('search', query: ['tag' => ['a', 'b']]);
$client->post('search', ['tag' => ['a', 'b']], 'application/x-www-form-urlencoded');

$client->post('documents', [
    [
        'name' => 'metadata',
        'contents' => ['title' => 'Invoice', 'paid' => false],
        'headers' => ['Content-Type' => 'application/json'],
    ],
    ['name' => 'file', 'filename' => 'invoice.pdf', 'contents' => fopen('invoice.pdf', 'rb')],
], 'multipart/form-data');
```

Both search calls send `tag=a&tag=b`. String subkeys and object keys use bracket notation, including numeric keys on objects. For example, a nested map can send `address[home][city]=Madrid` with the brackets URL-encoded. Lists of records retain their indices. The form reader returns literal field names and groups repeated names. API-specific field names and list conventions belong to the caller. The multipart encoder sets the matching boundary.

An uploaded file can be a PSR-7 `UploadedFileInterface`. The encoder reads its filename and media type, checks the upload result and rewinds seekable streams. Use a separate stream per file. A list under one field repeats that field. In a multipart body an explicit JSON part can contain structured values. Use `MultipartFile` from `SDKClient\Serializers` to preserve an upload in a prepared payload and fail if it reaches the JSON encoder.

A PSR-7 stream supplied as the entire request body contains the final bytes. For example, `$client->post('/value', \GuzzleHttp\Psr7\Utils::streamFor('null'), 'application/json')` sends the JSON literal `null`. Passing PHP `null` omits the body.

When building a query or form, keep the keys of nested objects nonempty and free of brackets. A field such as `filter[x]` cannot also be supplied by a nested `filter` object with an `x` property. A flat name such as `subject[]` can still repeat. Use a list for `expand=a&expand=b` and an object with numeric keys for `expand[0]=a&expand[1]=b`. This applies at every nesting level.

For a comma-separated query parameter, encode each item before joining. This keeps a comma inside an ID distinct from a separator. Pass the resulting string to `request()`. The `get()` shortcut takes an array.

```php
use SDKClient\Serializers\FormSerializer;

$query = FormSerializer::query(['ids' => ['a,b', 'c']], csv: ['ids']);
$client->request('GET', 'search', query: $query); // search?ids=a%2Cb,c
```

## CSV and JSON records

```php
$rows = [
    ['id' => 1, 'name' => 'Ana'],
    ['id' => 2, 'name' => 'David'],
];

$client->post('contacts/import', $rows, 'text/csv');
$client->post('events', $rows, 'application/x-ndjson');
```

CSV uses commas. The first row contains the column names. Keep column names unique and in the same order across records. The reader strips a UTF-8 BOM only at the start of the header and returns field values as strings.

The writer encodes booleans as `1` and `0`. A row with a single empty value is written as `""` so it survives a round trip. The reader skips blank lines after the header. Both `null` and an empty string round-trip as `''`. It preserves commas, quotes and line breaks inside quoted fields.

JSON record formats accept any iterable. Use `application/x-ndjson`, `application/ndjson`, `application/jsonl` or `application/json-seq`. When passing a generator, errors can occur during the upload as the client consumes it.
