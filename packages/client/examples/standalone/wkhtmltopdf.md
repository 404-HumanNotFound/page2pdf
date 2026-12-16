# Replacing wkhtmltopdf with page2pdf/client

A worked example: a plain PHP application with no Composer that builds PDFs by writing HTML to
temporary files and running `wkhtmltopdf` (modelled on the `PDF` class of an older in-house
application, which also prints whole pages by URL). Nothing here needs a framework.

## 1. Install the package without Composer

Copy `autoload.php` and `src/` from `packages/client` into the application, e.g.
`libraries/vendor/page2pdf-client/`, and load it once:

```php
require __DIR__ . '/vendor/page2pdf-client/autoload.php';
```

It needs PHP 8.1+, ext-json, ext-mbstring and, for the default transport, ext-curl. Nothing
else: the PSR-18 transport is optional and the only class that uses the PSR interfaces.

Keep the API key out of the code: read it from the environment (`fastcgi_param` /
`SetEnv` / the process environment).

```php
function pdf_client(): Page2Pdf\Client\Page2PdfClient
{
    static $client;

    return $client ??= new Page2Pdf\Client\Page2PdfClient(
        (string) getenv('PAGE2PDF_BASE_URL'),
        (string) getenv('PAGE2PDF_API_KEY'),
        defaults: ['paper' => 'A4', 'printBackground' => true],
        retry: new Page2Pdf\Client\RetryPolicy(maxRetries: 1, maxDelay: 5),
    );
}
```

## 2. HTML documents (`Output()`: temp files + `--header-html` / `--footer-html`)

Before:

```php
file_put_contents("$tmp.header.html", $headerCode);   // with a subst() script for page numbers
file_put_contents("$tmp.footer.html", $footerCode);
exec("wkhtmltopdf --orientation P --page-size A4 --margin-bottom 20 --header-spacing 5 "
   . "--javascript-delay 500 $tmp.html --header-html $tmp.header.html "
   . "--footer-html $tmp.footer.html $tmp.pdf", $out, $exit);
if ($exit !== 0) { panic('Error generating PDF'); }
// … then send / save $tmp.pdf according to $dest (I, D, F, FI, FD, S, M)
```

After: the main HTML, header and footer go in one request, and the PDF is streamed into the
same `$tmp.pdf`, so the code that delivers it by `$dest` doesn't change.

```php
$sink = fopen("$tmp.pdf", 'wb');
try {
    pdf_client()->renderHtml(
        file_get_contents("$tmp.html"),
        [
            'orientation' => $orientation === 'L' ? 'landscape' : 'portrait',
            'paper'       => $format,                          // A4, A3, Letter, Legal
            'headerHtml'  => $headerCode,
            'footerHtml'  => $footerCode,
            'margins'     => ['top' => '30mm', 'bottom' => '20mm', 'left' => '10mm', 'right' => '10mm'],
            'waitFor'     => 'networkidle',                    // was --javascript-delay 500
        ],
        $assets,                                               // see "Images" below
        sink: $sink,
    );
} catch (Page2Pdf\Client\Page2PdfException $e) {
    panic("Error generating PDF ({$e->type?->value}, request {$e->requestId}): {$e->getMessage()}");
} finally {
    fclose($sink);
}
```

| wkhtmltopdf | page2pdf |
|---|---|
| `--page-size A4` | `paper` (`A4`, `A3`, `Letter`, `Legal`) |
| `--orientation P` / `L` | `orientation`: `portrait` / `landscape` |
| `--margin-bottom 20`, `--header-spacing 5`, `--footer-spacing 5` | `margins` (`top`/`bottom`/`left`/`right`, e.g. `'20mm'`). The header and footer are drawn **inside** the top and bottom margins, so make them tall enough. |
| `--header-html file`, `--footer-html file` | `headerHtml`, `footerHtml`: the HTML itself, not a file or URL |
| `subst()` script filling `.page` / `.topage` | no script runs in a header or footer. Use `<span class="pageNumber">` and `<span class="totalPages">` (also `date`, `title`, `url`). Fill everything else, such as user, print time and agency name, in PHP before sending. |
| header `<img src="https://site/logo.gif?…">` | header and footer can't load anything: use a data URI (`'data:image/gif;base64,' . base64_encode(file_get_contents($path))`) |
| `<base href="https://site">` + images from the site | still works for public hosts. page2pdf refuses private addresses, so for an intranet host send the images as `$assets` (`['logo.gif' => $bytes]`, referenced as `src="logo.gif"`). |
| `--enable-local-file-access` + `file://` paths | not possible. Send local files as `$assets`. |
| `--javascript-delay 500` (charts) | `waitFor`: `'networkidle'`, `'load'`, or a CSS selector that appears when the page is ready (e.g. `'#charts-done'`) |
| header/footer CSS from the page | Chromium renders headers with a tiny default font and none of the page's CSS. Put `style` attributes or a `<style>` block in `headerHtml`/`footerHtml` and set a font size. |
| exit code ≠ 0 | `Page2PdfException`: `type` (`ErrorType`), `requestId` (quote it when checking page2pdf's log), `isTransient()` for "try again later" |
| `noHeadersOrFooters()` | leave `headerHtml`/`footerHtml` out (or `null` to drop a default) and use smaller margins |

`S` (return the PDF as a string) can skip the file: leave `sink` out and use
`$result->pdf()`.

## 3. Printing a page by URL (`printPageAsPDF()`, `printListPageAsPDF()`)

Before, the page was fetched again by wkhtmltopdf with the user's token **in the URL**:

```php
passthru("wkhtmltopdf … \"https://{$host}{$uri}&client_id={$client}&access_token={$token}&output=pdf\" -");
```

After, the token travels as a header that page2pdf sends to that origin only, never to other
hosts, never in a URL or log:

```php
$result = pdf_client()->renderUrl(
    "https://{$host}{$uri}" . (str_contains($uri, '?') ? '&' : '?') . http_build_query(['client_id' => $client, 'output' => 'pdf']),
    ['headerHtml' => $header, 'footerHtml' => $footer, 'margins' => ['top' => '25mm', 'bottom' => '20mm'], 'waitFor' => 'networkidle'],
    credentials: ['headers' => ['Authorization' => 'Bearer ' . $token]],
);
header('Content-Type: application/pdf');
header('Content-Disposition: inline; filename="' . $filename . '"');
echo $result->pdf();
```

What this needs:

- **page2pdf key**: its `allowed-targets` must match the site's URLs, and it must allow the
  header: `PAGE2PDF_PEPPER=… php spark page2pdf:create-key my-app --target '^https://app\.example\.com/.*$' --credential-header Authorization`.
- **The site** must accept `Authorization: Bearer <token>` as well as `?access_token=`, and be
  reachable from page2pdf on a public address over https.
- **No POST**: wkhtmltopdf's `--post` replayed a form. page2pdf only GETs, so a page printed
  after a POST must be reachable by GET, for example by saving the posted filters server-side
  under a one-time id and passing that id in the URL.
- **Headers/footers** that read `page`/`topage`/`title` from their own query string
  (`pdf_header.php?…`) become `headerHtml`/`footerHtml` strings built in PHP, with
  `pageNumber`/`totalPages` spans.
- **Long lists printed in chunks** and joined with `pdfunite` can stay that way: render each
  chunk's URL and join the files as before (each chunk numbers its own pages).

## 4. A PSR-18 client instead of cURL

If the application already ships a PSR-18 client (Guzzle, Symfony HttpClient, …) and its
autoloader:

```php
$factory = new GuzzleHttp\Psr7\HttpFactory();
$client  = new Page2Pdf\Client\Page2PdfClient(
    $baseUrl,
    $apiKey,
    transport: new Page2Pdf\Client\Transport\Psr18Transport(
        new GuzzleHttp\Client(['timeout' => 60, 'connect_timeout' => 10, 'stream' => true]),
        $factory,
        $factory,
    ),
);
```

Timeouts and TLS are then that client's settings; `stream => true` keeps the PDF from being
buffered before it reaches the sink.
