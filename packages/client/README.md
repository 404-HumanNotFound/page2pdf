# page2pdf/client

> **Read-only mirror.** This package is developed in [404-HumanNotFound/page2pdf](https://github.com/404-HumanNotFound/page2pdf) under `packages/client`, and copied here automatically so Composer can install it. Send changes and issues there.

A PHP client for the page2pdf API (`POST /v1/render`, `GET /v1/health`, `GET /v1/capabilities`).
It is framework-free and dependency-free, uses PSR-4 with one class per file, and supports PHP 8.1+.

- Works in **Composer** projects and in **plain PHP** projects (`autoload.php`).
- HTTP goes through a **pluggable transport**: cURL by default, any **PSR-18** client, or your own.
- Has no dependency on `page2pdf/renderer`, Gotenberg or Guzzle (Guzzle is used only in the tests).

Requirements: `ext-json` and `ext-mbstring`. The default transport also needs `ext-curl`. `Psr18Transport` needs `psr/http-client`, `psr/http-factory` and an implementation, and is the only class that uses them.

## Install

**Composer**, from the mirror repository (not on Packagist):

```json
"repositories": [{ "type": "vcs", "url": "https://github.com/404-HumanNotFound/page2pdf-client.git" }],
"require": { "page2pdf/client": "^3.0" }
```

**Without Composer**: copy `autoload.php` and `src/` into your project and require the loader once:

```php
require __DIR__ . '/vendor/page2pdf-client/autoload.php';
```

## Use

```php
use Page2Pdf\Client\{Page2PdfClient, Page2PdfException, RetryPolicy};

$client = new Page2PdfClient(
    'https://pdf.example.com',
    getenv('PAGE2PDF_API_KEY'),                 // p2p_<keyId>_<secret>, minted on the page2pdf host
    defaults: ['paper' => 'A4', 'margins' => ['top' => '50mm', 'bottom' => '20mm']],
    retry: new RetryPolicy(maxRetries: 1, maxDelay: 5),
);

// HTML (preferred): images by name as assets
$result = $client->renderHtml($html, ['filename' => 'invoice.pdf', 'footerHtml' => $footer], ['logo.png' => $png]);
$pdf    = $result->pdf();

// Stream into a file or php://output instead of memory
$client->renderHtml($html, [], [], sink: fopen('/tmp/out.pdf', 'wb'));

// A URL page2pdf's key allows, as the user (sent to that origin only)
$client->renderUrl('https://app.example.com/print/7', [], ['headers' => ['Authorization' => 'Bearer …']]);

$client->health()->isUp();
```

- **Options** (`paper`, `orientation`, `margins`, `headerHtml`, `footerHtml`, `printBackground`, `waitFor`, `filename`) are merged over the constructor's `defaults` one setting at a time, and margins side by side. `null` drops a default, and unknown keys are dropped.
- **Results**: `RenderResult` holds `pdf` (null when streamed to a sink), `requestId` (page2pdf's `X-Request-Id`), `filename`, `bytes`, `contentLength`, `durationMs` and `attempts`.
- **Errors**: every failure is a `Page2PdfException` with an `ErrorType`. These are page2pdf's problem types (`unauthorized`, `rate-limited`, `unavailable`, …) and the client's own (`configuration`, `invalid-argument`, `connection-failed`, `tls`, `timeout`, `truncated`, `not-pdf`, `sink-write-failed`, `unexpected-response`). It also carries `status`, `requestId`, `retryAfter`, `problemType`/`title`/`detail`, `attempts` and `isTransient()`. Messages never contain the API key, a credential or the document.
- **Retries**: `RetryPolicy` makes no retries unless you give it some. It honours `Retry-After` up to `maxDelay` and otherwise backs off exponentially. It never retries after it has written to a sink.
- **Capabilities**: `capabilities()` reads page2pdf's published rules. Passing them to `useCapabilities()` makes the client refuse a request page2pdf would refuse, before sending it, and lets the render timeout follow page2pdf's `suggestedClientSeconds`. Cache `toArray()` and rebuild with `Capabilities::fromArray()`.
- **Security**: the base URL must be https, except on loopback, because the key goes with every request.

## Transports

| Transport | When | Timeouts and TLS |
|---|---|---|
| `CurlTransport` (default) | ext-curl available | from the client: `timeout`, `connectTimeout`, `healthTimeout`, `verifyTls`, `caBundle` |
| `Psr18Transport` | the project already has a PSR-18 client, or has no ext-curl | from the PSR-18 client's own configuration (PSR-18 has no per-request options) |
| your own `Transport` | anything else | yours |

```php
use Page2Pdf\Client\Transport\Psr18Transport;

$factory = new GuzzleHttp\Psr7\HttpFactory();               // PSR-17 request + stream factory
$client  = new Page2PdfClient($baseUrl, $apiKey, transport: new Psr18Transport(
    new GuzzleHttp\Client(['timeout' => 60, 'connect_timeout' => 10, 'stream' => true]),
    $factory,
    $factory,
));
```

Give the PSR-18 client a timeout of at least `$client->renderTimeout()`, which is 45 s or page2pdf's suggestion. With a shorter one, a busy page2pdf looks like a client failure. Set the client to stream responses (`stream => true` in Guzzle), or the whole PDF is buffered before the first byte reaches a sink.

To write your own transport, implement `Transport::send(Request, $onResponse, $onChunk): Response`. Call `$onResponse(status, headers)` once, then `$onChunk($bytes)` as the body arrives, and stop when it returns `false`. Do not follow redirects. Throw `TransportException` with an `ErrorType` for connection, TLS, timeout or truncation failures, and keep header values out of the message. The client applies page2pdf's rules (error bodies, the PDF check, sinks, retries) the same way for every transport.

## Replacing wkhtmltopdf

See [examples/standalone/wkhtmltopdf.md](examples/standalone/wkhtmltopdf.md). It shows how to replace a plain PHP app's `exec('wkhtmltopdf …')` calls, both HTML files with header and footer files and URL prints with a token in the query string, with a mapping of every option. Runnable versions are in `examples/standalone/render-html.php` and `render-url.php`.

## Tests

```bash
composer install && vendor/bin/phpunit
```

Every client test runs over both transports (`CurlTransportTest`, and `Psr18TransportTest` with Guzzle) against a fake page2pdf served by `php -S` on loopback (`tests/Fixtures/fake-server.php`). `StandaloneAutoloadTest` renders from a fresh PHP process that loads only `autoload.php`. The page2pdf repository runs the same tests as its `Client` suite.
