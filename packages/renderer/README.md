# page2pdf/renderer

Framework-independent PHP 8.3+ package for rendering HTML or allowed URLs to PDF through **Gotenberg 9** (supported major version: 9), built on the official `gotenberg/gotenberg-php` 3.x client.

- **Safe defaults**: only the options defined in `RenderOptions` are forwarded. Cookies, extra HTTP headers, stages and other caller fields are never passed through. URL rendering needs a `UrlPolicy`, and an empty allow-list allows nothing.
- **Streaming**: the client builds the request; the package sends it with its own cURL code, checks the status first, calls `onStart(status, contentLength)` before the first byte, then `onChunk($chunk)` per chunk (return `false` to stop). Error statuses throw before anything is sent.
- **No framework, no env vars**: the application passes the renderer URL, basic auth, allow-list and time limits.

```php
use Page2Pdf\Renderer\{Renderer, RendererConfig, RenderOptions, UrlPolicy};

$renderer = new Renderer(new RendererConfig('http://127.0.0.1:3000', renderTimeout: 30));

$result = $renderer->streamHtml(
    $html,
    ['logo.png' => $pngBytes],
    RenderOptions::fromArray(['paper' => 'A4', 'filename' => 'invoice.pdf']),
    onStart: function (int $status, ?int $length) { header('Content-Type: application/pdf'); /* … */ },
    onChunk: function (string $chunk): bool { echo $chunk; flush(); return connection_aborted() === 0; },
);

$policy = new UrlPolicy(['^https://[a-z0-9-]+\.example\.com/.*$']);
$renderer->streamUrl($url, $policy, new RenderOptions(), $onStart, $onChunk);
```

Exceptions (all `RendererException`): `InvalidOptionsException` (400), `UrlNotAllowedException` (403), `RenderFailedException` (422), `RenderTimeoutException` (504), `RendererUnavailableException` (502/503), `ConfigurationException`. After streaming starts, failures are reported in the returned `StreamResult` (`complete`, `client_aborted`, `upstream_failed`, `length_mismatch`).

## Things the package cannot do

- **Temporary files**: the client keeps each string in `php://temp`, which spills to a file above 2 MB. Put `sys_temp_dir` on tmpfs if documents must stay off disk.
- **Redirects and page resources**: the package checks only the URL it is given. Run Gotenberg with `--chromium-deny-private-ips` and a scheme deny-list (see `examples/compose.yaml`).
- **Host configuration**: nginx, PHP, swap and Docker are not configured by Composer. Copy `examples/compose.yaml` (and `compose.basic-auth.yaml` if needed) into your deployment and review it. Do not run it from `vendor/`.
- **Updates**: you update Gotenberg yourself. Pin an exact version and update it monthly, or sooner for security releases.
