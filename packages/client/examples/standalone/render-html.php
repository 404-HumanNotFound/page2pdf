<?php

/**
 * Plain PHP, no Composer: render an HTML document with a header and footer to a file, the way
 * a wkhtmltopdf call with --header-html / --footer-html did (see wkhtmltopdf.md).
 *
 *     PAGE2PDF_BASE_URL=https://pdf.example.com PAGE2PDF_API_KEY=p2p_… php render-html.php out.pdf
 */

declare(strict_types=1);

use Page2Pdf\Client\ErrorType;
use Page2Pdf\Client\Page2PdfClient;
use Page2Pdf\Client\Page2PdfException;
use Page2Pdf\Client\RetryPolicy;

require __DIR__ . '/../../autoload.php'; // in a project: wherever the package was copied

$output = $argv[1] ?? 'document.pdf';

$client = new Page2PdfClient(
    (string) getenv('PAGE2PDF_BASE_URL'),
    (string) getenv('PAGE2PDF_API_KEY'),
    defaults: ['paper' => 'A4', 'orientation' => 'portrait', 'printBackground' => true],
    retry: new RetryPolicy(maxRetries: 1, maxDelay: 5),
);

$title    = 'Activity report';
$printed  = date('Y-m-d H:i:s');
$username = 'jbloggs';

// Header and footer are Chromium templates: no JavaScript and no remote resources. Page
// numbers come from the pageNumber / totalPages classes; images must be data URIs; set a font
// size (the default is tiny) and keep the CSS inline.
$logo   = 'data:image/png;base64,' . base64_encode((string) file_get_contents(__DIR__ . '/logo.png'));
$header = '<div style="font: 10pt sans-serif; width: 100%; margin: 0 10mm; border-bottom: 1px solid #000; display: flex; justify-content: space-between">'
    . '<span>' . htmlspecialchars($title) . '</span><img src="' . $logo . '" style="height: 12mm"></div>';
$footer = '<div style="font: 8pt sans-serif; width: 100%; margin: 0 10mm; border-top: 1px solid #000; display: flex; justify-content: space-between">'
    . '<span>Page <span class="pageNumber"></span> of <span class="totalPages"></span></span>'
    . '<span>Printed on ' . htmlspecialchars($printed) . ' by ' . htmlspecialchars($username) . '</span></div>';

// Images the body uses go with the request as assets, referenced by name. (A remote https
// URL works too if page2pdf can reach it; private addresses are refused.)
$html = '<!doctype html><html><head><meta charset="utf-8"><style>body { font-family: sans-serif }</style></head><body>'
    . '<h1>' . htmlspecialchars($title) . '</h1><p><img src="logo.png" style="height: 20mm"></p><p>Hello from page2pdf.</p>'
    . '</body></html>';

$sink = fopen($output, 'wb');

try {
    $result = $client->renderHtml(
        $html,
        [
            'headerHtml' => $header,
            'footerHtml' => $footer,
            'margins'    => ['top' => '30mm', 'bottom' => '20mm', 'left' => '10mm', 'right' => '10mm'],
            'waitFor'    => 'networkidle', // instead of --javascript-delay, e.g. for charts
            'filename'   => basename($output),
        ],
        ['logo.png' => (string) file_get_contents(__DIR__ . '/logo.png')],
        sink: $sink,
    );
    fclose($sink);
    echo "Wrote {$result->bytes} bytes to {$output} (page2pdf request {$result->requestId})\n";
} catch (Page2PdfException $e) {
    fclose($sink);
    unlink($output); // a failed render can leave a partial PDF in the sink

    fwrite(STDERR, sprintf(
        "PDF failed (%s%s): %s\n",
        $e->type?->value ?? 'error',
        $e->requestId !== null ? ", request {$e->requestId}" : '',
        $e->getMessage(),
    ));
    exit($e->type === ErrorType::Configuration ? 2 : 1);
}
