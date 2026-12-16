<?php

/**
 * Plain PHP, no Composer: print a page of your own site as the signed-in user, the way
 * `wkhtmltopdf "https://…?access_token=…"` did, without putting the token in the URL.
 *
 *     PAGE2PDF_BASE_URL=https://pdf.example.com PAGE2PDF_API_KEY=p2p_… \
 *         php render-url.php https://app.example.com/report?id=7 "$ACCESS_TOKEN" out.pdf
 *
 * page2pdf side: the key's allowed-targets must match the URL, and the key must allow the
 * header (`php spark page2pdf:create-key my-app --target … --credential-header Authorization`). The page
 * must accept `Authorization: Bearer` and be reachable from page2pdf (no private addresses).
 * There is no POST: a page printed this way must render from a GET.
 */

declare(strict_types=1);

use Page2Pdf\Client\Page2PdfClient;
use Page2Pdf\Client\Page2PdfException;

require __DIR__ . '/../../autoload.php';

[, $url, $token, $output] = $argv + [null, '', '', 'page.pdf'];

$client = new Page2PdfClient((string) getenv('PAGE2PDF_BASE_URL'), (string) getenv('PAGE2PDF_API_KEY'));

try {
    // Optional: let the client refuse what page2pdf would (unknown credential names, bad
    // options) before sending. Cache $caps->toArray() in a real app; it changes rarely.
    $client->useCapabilities($client->capabilities());

    $sink   = fopen($output, 'wb');
    $result = $client->renderUrl(
        $url,
        [
            'orientation' => 'portrait',
            'margins'     => ['top' => '20mm', 'bottom' => '20mm'],
            'footerHtml'  => '<div style="font: 8pt sans-serif; width: 100%; text-align: right; margin: 0 10mm">Page <span class="pageNumber"></span> of <span class="totalPages"></span></div>',
            'waitFor'     => 'networkidle',
        ],
        credentials: ['headers' => ['Authorization' => 'Bearer ' . $token]], // sent to the URL's origin only
        sink: $sink,
    );
    fclose($sink);
    echo "Wrote {$result->bytes} bytes to {$output}\n";
} catch (Page2PdfException $e) {
    if (isset($sink) && is_resource($sink)) {
        fclose($sink);
        unlink($output);
    }
    fwrite(STDERR, "PDF failed ({$e->type?->value}): {$e->getMessage()}\n");
    exit(1);
}
