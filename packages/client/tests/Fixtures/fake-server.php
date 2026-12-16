<?php

/**
 * Router for `php -S`: a stand-in for page2pdf used by the client tests (see FakePage2Pdf).
 * Render behaviour is picked by the request's options.filename so each test can choose it;
 * health behaviour by a prefix on the path (/degraded/v1/health, /garbage/v1/health).
 */
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$rid  = $_SERVER['HTTP_X_REQUEST_ID'] ?? 'none';

if (str_ends_with($path, '/v1/health')) {
    header('X-Request-Id: ' . $rid);
    switch ($path) {
        case '/degraded/v1/health':
            http_response_code(503);
            header('Content-Type: application/json');
            echo json_encode(['status' => 'degraded', 'renderer' => 'down']);
            break;

        case '/garbage/v1/health':
            header('Content-Type: text/html');
            echo '<html>Welcome to nginx</html>';
            break;

        default:
            header('Content-Type: application/json');
            echo json_encode(['status' => 'ok', 'renderer' => 'up']);
    }

    return true;
}

$problem = static function (int $status, string $detail, array $headers = [], ?string $type = null) use ($rid): bool {
    http_response_code($status);
    header('Content-Type: application/problem+json');
    header('X-Request-Id: ' . $rid);
    foreach ($headers as $h) {
        header($h);
    }
    echo json_encode(array_filter(['type' => $type, 'title' => 'Error', 'status' => $status, 'detail' => $detail, 'requestId' => $rid]));

    return true;
};

if (str_ends_with($path, '/v1/capabilities')) {
    if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer p2p_testKeyId0001_' . str_repeat('s', 43)) {
        return $problem(401, 'The API key is missing, unknown or disabled.', ['WWW-Authenticate: Bearer'], 'urn:page2pdf:problem:unauthorized');
    }
    header('Content-Type: application/json');
    header('X-Request-Id: ' . $rid);
    if ($path === '/garbage/v1/capabilities') {
        echo '<html>Welcome to nginx</html>';

        return true;
    }
    // Mirrors page2pdf's CapabilitiesDocument (version 1); /v2/ asks for an unsupported version.
    echo json_encode(fake_capabilities($path === '/v2/v1/capabilities' ? 2 : 1));

    return true;
}

// The health/capabilities test prefixes still render normally.
$path = (string) preg_replace('#^/(?:degraded|garbage|v2)(?=/v1/render$)#', '', $path);

if ($path !== '/v1/render' || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    return $problem(404, 'Not found.');
}
if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer p2p_testKeyId0001_' . str_repeat('s', 43)) {
    return $problem(401, 'The API key is missing, unknown or disabled.', ['WWW-Authenticate: Bearer'], 'urn:page2pdf:problem:unauthorized');
}

$body = json_decode(file_get_contents('php://input'), true);
$pdf  = static function (string $content, array $headers = []) use ($rid): bool {
    header('Content-Type: application/pdf');
    header('X-Request-Id: ' . $rid);
    foreach ($headers as $h) {
        header($h);
    }
    echo $content;

    return true;
};

switch ($body['options']['filename'] ?? 'document.pdf') {
    case 'busy.pdf':
        return $problem(503, 'All render slots are busy. Try again shortly.', ['Retry-After: 5'], 'urn:page2pdf:problem:unavailable');

    case 'typed.pdf':
        // A type URN that disagrees with the status: the URN wins.
        return $problem(400, 'The page failed to load.', [], 'urn:page2pdf:problem:render-failed');

    case 'html502.pdf':
        // An nginx error page in front of page2pdf: no problem+json.
        http_response_code(502);
        header('Content-Type: text/html');
        echo '<html><body><h1>502 Bad Gateway</h1>secret-ish upstream detail</body></html>';

        return true;

    case 'nocontent.pdf':
        http_response_code(204);

        return true;

    case 'flaky.pdf':
        // 503 the first time each request ID is seen, then a PDF.
        $counter = sys_get_temp_dir() . '/p2p-fake-flaky-' . md5($rid);
        if (! is_file($counter)) {
            touch($counter);

            return $problem(503, 'All render slots are busy. Try again shortly.', ['Retry-After: 1'], 'urn:page2pdf:problem:unavailable');
        }
        unlink($counter);

        return $pdf("%PDF-1.7 flaky\n%%EOF\n");

    case 'slowretry.pdf':
        return $problem(429, 'Rate limit exceeded.', ['Retry-After: 60'], 'urn:page2pdf:problem:rate-limited');

    case 'truncated.pdf':
        // Claims more than it sends (php -S honours an explicit Content-Length).
        return $pdf('%PDF-1.7 short', ['Content-Length: 100']);

    case 'notpdf.pdf':
        return $pdf('<html>not a pdf</html>');

    case 'big.pdf':
        // Several write callbacks' worth, so streaming is exercised.
        $content = '%PDF-1.7' . str_repeat("0123456789abcdef\n", 20_000);

        return $pdf($content, ['Content-Length: ' . strlen($content)]);

    case 'named.pdf':
        return $pdf("%PDF-1.7\n", [
            'Content-Disposition: inline; filename="Invoice _.pdf"; filename*=UTF-8\'\'Invoice%20%C2%A3.pdf',
        ]);

    case 'unsafe.pdf':
        return $pdf("%PDF-1.7\n", ['Content-Disposition: inline; filename="../../etc/passwd.pdf"']);

    case 'badid.pdf':
        return $pdf("%PDF-1.7\n", ['X-Request-Id: bad id with spaces']);

    case 'echo.pdf':
        // Returns the request it got, wrapped to look like a PDF, so tests can inspect it.
        return $pdf('%PDF-' . json_encode($body), ['Content-Disposition: inline; filename="echo.pdf"']);

    default:
        return $pdf("%PDF-1.7\n%%EOF\n");
}

/** page2pdf's capabilities document, as its CapabilitiesDocument builds it with default settings. */
function fake_capabilities(int $version = 1): array
{
    return [
        'version'   => $version,
        'requestId' => ['maxLength' => 128, 'charset' => 'alnum._:-'],
        'request'   => ['maxBodyBytes' => 10_485_760],
        'options'   => [
            'keys'             => ['paper', 'orientation', 'margins', 'headerHtml', 'footerHtml', 'printBackground', 'waitFor', 'filename'],
            'paper'            => ['A4', 'A3', 'Letter', 'Legal'],
            'orientation'      => ['portrait', 'landscape'],
            'marginSides'      => ['top', 'bottom', 'left', 'right'],
            'marginUnits'      => ['mm', 'cm', 'in', 'px', 'pt', 'pc'],
            'waitFor'          => ['keywords' => ['load', 'networkidle'], 'selectorMaxLength' => 256],
            'templateMaxBytes' => 1_048_576,
            'filename'         => ['minLength' => 5, 'maxLength' => 200, 'extension' => '.pdf'],
            'defaults'         => ['paper' => 'A4', 'orientation' => 'portrait', 'margins' => ['top' => '50mm', 'bottom' => '20mm', 'left' => '10mm', 'right' => '10mm'], 'printBackground' => true, 'waitFor' => 'load', 'filename' => 'document.pdf'],
        ],
        'assets' => ['max' => 100, 'nameMaxLength' => 128, 'nameCharset' => 'alnum._-', 'nameFirst' => 'alnum', 'reservedNames' => ['index.html', 'header.html', 'footer.html']],
        'credentials' => [
            'maxHeaders' => 10, 'maxCookies' => 10, 'maxNameLength' => 64, 'nameCharset' => 'rfc9110-token',
            'maxHeaderValueBytes' => 8192, 'maxCookieValueBytes' => 4096, 'maxCookiePathLength' => 256,
            'refusedHeaders' => ['host', 'cookie', 'content-length', 'content-type', 'transfer-encoding', 'connection', 'keep-alive', 'upgrade', 'te', 'trailer', 'expect', 'origin', 'referer'],
            'refusedHeaderPrefixes' => ['proxy-', 'sec-'],
            'cookieValueCharset'    => 'rfc6265-cookie-octet',
        ],
        'timeouts' => ['renderSeconds' => 30, 'queueWaitSeconds' => 10, 'suggestedClientSeconds' => 45],
        'key'      => ['id' => 'testKeyId0001', 'name' => 'wq-test', 'rateLimitPerMinute' => 60, 'allowCredentials' => true, 'credentialHeaders' => ['Authorization'], 'credentialCookies' => ['ci_session']],
    ];
}
