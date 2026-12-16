<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * End-to-end: runs the API under PHP's built-in server against a real
 * Gotenberg (bin/install-renderer.sh). Skipped when no renderer answers at
 * P2P_E2E_RENDERER_URL (default http://127.0.0.1:3000).
 *
 * @internal
 */
final class RenderEndpointTest extends TestCase
{
    private const PEPPER = 'e2e-pepper';

    /** @var resource|null */
    private static $server = null;
    private static string $base = '';
    private static string $dir = '';
    private static string $key = '';
    private static string $limitedKey = '';
    private static string $credentialsKey = '';

    public static function setUpBeforeClass(): void
    {
        $renderer = getenv('P2P_E2E_RENDERER_URL') ?: 'http://127.0.0.1:3000';
        $health   = @file_get_contents($renderer . '/health', false, stream_context_create(['http' => ['timeout' => 3]]));
        if ($health === false || ! str_contains($health, '"up"')) {
            self::markTestSkipped("No Gotenberg at $renderer; run bin/install-renderer.sh.");
        }

        self::$dir = sys_get_temp_dir() . '/p2p-e2e-' . bin2hex(random_bytes(4));
        mkdir(self::$dir . '/locks', 0700, true);

        $keys = [];
        foreach (['main' => 60, 'limited' => 2, 'credentials' => 60] as $name => $rate) {
            $id     = substr(str_shuffle(str_repeat('ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789', 2)), 0, 12);
            $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $keys[] = [
                'id'              => $id,
                'name'            => $name,
                'secretHash'      => hash_hmac('sha256', $secret, self::PEPPER),
                'allowed-targets' => ['^https://example\.com/.*$', '^https://localhost/.*$'],
                'rateLimit'       => $rate,
                'enabled'         => true,
            ];
            $key = "p2p_{$id}_{$secret}";
            match ($name) {
                'main'        => self::$key = $key,
                'limited'     => self::$limitedKey = $key,
                'credentials' => self::$credentialsKey = $key,
            };
            if ($name === 'credentials') {
                $keys[array_key_last($keys)] += [
                    'allow-credentials'  => true,
                    'credential-headers' => ['Authorization'],
                    'credential-cookies' => ['ci_session'],
                ];
            }
        }
        file_put_contents(self::$dir . '/auth.json', json_encode(['keys' => $keys]));

        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($sock, false);
        fclose($sock);
        $port       = (int) substr($name, strrpos($name, ':') + 1);
        self::$base = "http://127.0.0.1:$port";

        $root = dirname(__DIR__, 2);
        // The test's values first: with +, the left operand wins, and CI4's test bootstrap
        // has already loaded any developer .env into getenv().
        $env  = [
            'CI_ENVIRONMENT'           => 'production',
            'PAGE2PDF_RENDERER_URL'    => $renderer,
            'PAGE2PDF_AUTH_CONFIG'     => self::$dir . '/auth.json',
            'PAGE2PDF_PEPPER'          => self::PEPPER,
            'PAGE2PDF_MAX_BODY_MB'     => '1',
            'PAGE2PDF_REQUIRE_HTTPS'   => 'false',
            'PAGE2PDF_LOCK_DIR'        => self::$dir . '/locks',
            // A developer .env may set this, and in production it fails every render
            // closed. CI4's DotEnv replaces empty values, so unset it with "null",
            // which env() reads as null.
            'PAGE2PDF_DEV_HOST_MAP'    => 'null',
        ] + getenv();
        // EGPCS fills $_ENV from the process environment, so CI4's DotEnv (which only
        // fills empty $_ENV entries) can't replace these values with the developer .env.
        $cmd = [PHP_BINARY, '-d', 'variables_order=EGPCS', '-S', "127.0.0.1:$port", '-t', "$root/public", "$root/vendor/codeigniter4/framework/system/rewrite.php"];
        self::$server = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', self::$dir . '/server.log', 'a'], 2 => ['file', self::$dir . '/server.log', 'a']], $pipes, "$root/public", $env);

        for ($i = 0; $i < 50; $i++) {
            if (@fsockopen('127.0.0.1', $port) !== false) {
                return;
            }
            usleep(100_000);
        }
        self::fail('API server did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
    }

    /**
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function call(string $method, string $path, ?string $body = null, array $headers = []): array
    {
        $ch = curl_init(self::$base . $path);
        $respHeaders = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 90,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_HEADERFUNCTION => static function ($h, string $line) use (&$respHeaders): int {
                if (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $respHeaders[strtolower(trim($k))] = trim($v);
                }

                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $out    = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return ['status' => $status, 'headers' => $respHeaders, 'body' => $out];
    }

    private function render(array $payload, ?string $key = null, array $extra = []): array
    {
        return $this->call('POST', '/v1/render', json_encode($payload), [
            'Authorization: Bearer ' . ($key ?? self::$key),
            'Content-Type: application/json',
            ...$extra,
        ]);
    }

    private function assertProblem(int $status, array $r): void
    {
        $this->assertSame($status, $r['status'], $r['body']);
        $this->assertStringStartsWith('application/problem+json', $r['headers']['content-type'] ?? '');
        $json = json_decode($r['body'], true);
        $this->assertSame($status, $json['status']);
        $this->assertNotEmpty($json['requestId']);
    }

    public function testHealth(): void
    {
        $r = $this->call('GET', '/v1/health');
        $this->assertSame(200, $r['status']);
        $this->assertSame(['status' => 'ok', 'renderer' => 'up'], json_decode($r['body'], true));
    }

    public function testHtmlRenderStreamsPdf(): void
    {
        $gif = 'R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==';
        $r   = $this->render([
            'source'  => ['type' => 'html', 'html' => '<!doctype html><html><body><h1>Hello page2pdf</h1><img src="pixel.gif"></body></html>', 'assets' => ['pixel.gif' => $gif]],
            'options' => [
                'paper'      => 'Letter',
                'footerHtml' => '<div style="font-size:9pt">Page <span class="pageNumber"></span> of <span class="totalPages"></span></div>',
                'filename'   => 'report.pdf',
            ],
        ], null, ['X-Request-Id: e2e-123']);

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame('application/pdf', $r['headers']['content-type']);
        $this->assertSame('inline; filename="report.pdf"', $r['headers']['content-disposition']);
        $this->assertSame('e2e-123', $r['headers']['x-request-id']);
        $this->assertStringStartsWith('%PDF-', $r['body']);
        $this->assertSame((int) $r['headers']['content-length'], strlen($r['body']));
        // Letter is 612 x 792 points.
        $this->assertMatchesRegularExpression('#/MediaBox\s*\[\s*0\s+0\s+612(\.0+)?\s+792#', $r['body']);
    }

    public function testUnauthorized(): void
    {
        $this->assertProblem(401, $this->render(['source' => ['type' => 'html', 'html' => 'x']], 'p2p_nope'));
    }

    public function testInvalidBody(): void
    {
        $this->assertProblem(400, $this->render(['source' => ['type' => 'html', 'html' => 'x'], 'options' => ['cookies' => []]]));
    }

    public function testUrlNotAllowed(): void
    {
        $this->assertProblem(403, $this->render(['source' => ['type' => 'url', 'url' => 'https://evil.example.org/?access_token=x']]));
    }

    public function testUrlResolvingToLoopbackIsRefused(): void
    {
        $this->assertProblem(403, $this->render(['source' => ['type' => 'url', 'url' => 'https://localhost/']]));
    }

    public function testUrlPlaceholderRefused(): void
    {
        $this->assertProblem(400, $this->render([
            'source'  => ['type' => 'url', 'url' => 'https://example.com/'],
            'options' => ['headerHtml' => '<span class="url"></span>'],
        ]));
    }

    public function testTooLarge(): void
    {
        $this->assertProblem(413, $this->render(['source' => ['type' => 'html', 'html' => str_repeat('x', 1_100_000)]]));
    }

    public function testRateLimit(): void
    {
        $payload = ['source' => ['type' => 'html', 'html' => '<p>rate</p>']];
        $this->assertSame(200, $this->render($payload, self::$limitedKey)['status']);
        $this->assertSame(200, $this->render($payload, self::$limitedKey)['status']);
        $r = $this->render($payload, self::$limitedKey);
        $this->assertProblem(429, $r);
        $this->assertArrayHasKey('retry-after', $r['headers']);
    }

    public function testFileUrlsInHtmlAreBlocked(): void
    {
        // The deny list stops file:// reads; the render still succeeds without the content.
        $r = $this->render(['source' => ['type' => 'html', 'html' => '<iframe src="file:///etc/passwd"></iframe><p>ok</p>']]);
        $this->assertSame(200, $r['status']);
        $this->assertStringNotContainsString('root:x:0', $r['body']);
    }

    public function testCapabilitiesNeedAKey(): void
    {
        $this->assertProblem(401, $this->call('GET', '/v1/capabilities'));
        $this->assertProblem(401, $this->call('GET', '/v1/capabilities', null, ['Authorization: Bearer p2p_nope']));
    }

    public function testCapabilitiesDescribeTheRulesAndTheKeysOwnPolicy(): void
    {
        $r = $this->call('GET', '/v1/capabilities', null, ['Authorization: Bearer ' . self::$credentialsKey, 'X-Request-Id: e2e-caps-1']);

        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertSame('private, max-age=300', $r['headers']['cache-control']);
        $this->assertSame('e2e-caps-1', $r['headers']['x-request-id']);
        $doc = json_decode($r['body'], true);
        $this->assertSame(1, $doc['version']);
        $this->assertSame(1024 * 1024, $doc['request']['maxBodyBytes'], 'PAGE2PDF_MAX_BODY_MB=1 in this suite');
        $this->assertSame('credentials', $doc['key']['name']);
        $this->assertSame(['Authorization'], $doc['key']['credentialHeaders']);
        $this->assertStringNotContainsString('example', $r['body'], 'allowed-targets are never published');
    }

    public function testUnknownRouteIsProblemJson(): void
    {
        $this->assertProblem(404, $this->call('GET', '/v1/nope'));
    }

    public function testUrlRender(): void
    {
        $r = $this->render(['source' => ['type' => 'url', 'url' => 'https://example.com/']]);
        if ($r['status'] === 422 || $r['status'] === 403) {
            $this->markTestSkipped('No outbound internet from the renderer: ' . $r['body']);
        }
        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertStringStartsWith('%PDF-', $r['body']);
    }

    public function testCredentialsRefusedForKeyWithoutPermission(): void
    {
        $r = $this->render(['source' => ['type' => 'url', 'url' => 'https://example.com/', 'credentials' => ['headers' => ['Authorization' => 'Bearer e2e-s3cr3t']]]]);
        $this->assertProblem(403, $r);
        $this->assertStringNotContainsString('e2e-s3cr3t', $r['body']);
    }

    public function testUnlistedCredentialNameRefused(): void
    {
        $r = $this->render(['source' => ['type' => 'url', 'url' => 'https://example.com/', 'credentials' => ['headers' => ['X-Api-Key' => 'e2e-s3cr3t']]]], self::$credentialsKey);
        $this->assertProblem(400, $r);
        $this->assertStringContainsString('X-Api-Key', $r['body']);
        $this->assertStringNotContainsString('e2e-s3cr3t', $r['body']);

        $r = $this->render(['source' => ['type' => 'url', 'url' => 'https://example.com/', 'credentials' => ['cookies' => [['name' => 'other', 'value' => 'e2e-s3cr3t']]]]], self::$credentialsKey);
        $this->assertProblem(400, $r);
    }

    public function testCredentialsRefusedForHtmlRenders(): void
    {
        $this->assertProblem(400, $this->render(['source' => ['type' => 'html', 'html' => '<p>x</p>', 'credentials' => ['headers' => ['Authorization' => 'Bearer t']]]], self::$credentialsKey));
    }

    public function testUrlRenderWithCredentialsLogsNoValues(): void
    {
        $secret = 'e2e-s3cr3t-' . bin2hex(random_bytes(4));
        $r      = $this->render(['source' => [
            'type'        => 'url',
            'url'         => 'https://example.com/',
            'credentials' => ['headers' => ['Authorization' => "Bearer $secret"], 'cookies' => [['name' => 'ci_session', 'value' => $secret]]],
        ]], self::$credentialsKey, ['X-Request-Id: e2e-cred-' . substr($secret, -8)]);
        if ($r['status'] === 422 || $r['status'] === 403) {
            $this->markTestSkipped('No outbound internet from the renderer: ' . $r['body']);
        }
        $this->assertSame(200, $r['status'], $r['body']);
        $this->assertStringStartsWith('%PDF-', $r['body']);

        $log = (string) @file_get_contents(dirname(__DIR__, 2) . '/writable/logs/log-' . date('Y-m-d') . '.log');
        $this->assertStringContainsString('requestId=e2e-cred-' . substr($secret, -8) . ' key=', $log);
        $this->assertMatchesRegularExpression('/requestId=e2e-cred-' . substr($secret, -8) . ' .*mode=url\+cred:h1c1/', $log);
        $this->assertStringNotContainsString($secret, $log);
        $this->assertStringNotContainsString($secret, (string) file_get_contents(self::$dir . '/server.log'));
    }
}
