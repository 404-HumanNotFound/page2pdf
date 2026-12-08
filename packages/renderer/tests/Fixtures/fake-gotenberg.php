<?php

// Router script for `php -S`: a stand-in for Gotenberg used by RendererTest.
// The Gotenberg-Trace header (the renderer's traceId) selects the behaviour.

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$mode = $_SERVER['HTTP_GOTENBERG_TRACE'] ?? 'ok';

if ($path === '/health') {
    header('Content-Type: application/json');
    echo '{"status":"up"}';
    return true;
}

if ($path !== '/forms/chromium/convert/html' && $path !== '/forms/chromium/convert/url') {
    http_response_code(404);
    return true;
}

// Echo what was received, so tests can check the forwarded fields.
if ($mode === 'echo') {
    header('Content-Type: application/pdf');
    // Run with -d enable_post_data_reading=0 so repeated "files" parts survive.
    $raw    = (string) file_get_contents('php://input');
    $fields = [];
    $files  = [];
    preg_match_all('/Content-Disposition: form-data; name="([^"]+)"(?:; filename="([^"]+)")?\r\n(?:[^\r\n]+\r\n)*\r\n(.*?)\r\n--/s', $raw, $m, PREG_SET_ORDER);
    foreach ($m as $part) {
        if ($part[2] !== '') {
            $files[] = $part[2];
        } else {
            $fields[$part[1]] = $part[3];
        }
    }
    $body   = '%PDF-1.4 ' . json_encode(['fields' => $fields, 'files' => $files, 'auth' => $_SERVER['PHP_AUTH_USER'] ?? null]);
    header('Content-Length: ' . strlen($body));
    echo $body;
    return true;
}

switch ($mode) {
    case 'fail400echo':
        // Real Gotenberg quotes a rejected form field back in its 400 body.
        $raw = (string) file_get_contents('php://input');
        preg_match('/name="extraHttpHeaders"\r\n\r\n(.*?)\r\n--/s', $raw, $m);
        http_response_code(400);
        echo "Invalid form data: form field 'extraHttpHeaders' is invalid (got '" . ($m[1] ?? '') . "')";
        return true;
    case 'origin503':
        http_response_code(503);
        echo "The expression 'window.location.origin === \"https://app.example.com\"' (waitForExpression) did not become true within the time limit. Increase it with --api-timeout (API_TIMEOUT)";
        return true;
    case 'forbidden403':
        http_response_code(403);
        echo 'Forbidden';
        return true;
    case 'auth401':
        http_response_code(401);
        echo 'Unauthorized';
        return true;
    case 'fail400':
        http_response_code(400);
        echo 'Invalid form data: page https://secret.example.com/x?access_token=abc123 failed';
        return true;
    case 'timeout503':
        http_response_code(503);
        echo 'Service Unavailable: time limit exceeded';
        return true;
    case 'deadline503':
        http_response_code(503);
        echo 'The request exceeded the time limit. Increase it with --api-timeout, or reduce the workload.';
        return true;
    case 'busy503':
        http_response_code(503);
        echo 'Service Unavailable';
        return true;
    case 'short':
        header('Content-Type: application/pdf');
        header('Content-Length: 100000');
        echo str_repeat('x', 1000);
        return true;
    default:
        header('Content-Type: application/pdf');
        $chunk = str_repeat('A', 8192);
        header('Content-Length: ' . (8192 * 64 + 9));
        echo '%PDF-1.4 ';
        for ($i = 0; $i < 64; $i++) {
            echo $chunk;
            flush();
        }
        return true;
}
