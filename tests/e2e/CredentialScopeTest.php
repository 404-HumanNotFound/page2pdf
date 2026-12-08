<?php

declare(strict_types=1);

use Page2Pdf\Renderer\Credentials;
use Page2Pdf\Renderer\Exception\RendererException;
use Page2Pdf\Renderer\Renderer;
use Page2Pdf\Renderer\RendererConfig;
use Page2Pdf\Renderer\RenderOptions;
use Page2Pdf\Renderer\UrlPolicy;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end proof that forwarded credentials reach only the target origin,
 * against a real Gotenberg: the Renderer renders https://app.test/page, whose
 * page loads from another port, a subdomain and another host, follows a
 * cross-host redirect and calls fetch(). The target (nginx) logs what arrived.
 *
 * Starts its own Docker stack (tests/e2e/credential-scope/compose.yaml) and
 * removes it afterwards. Skipped when Docker is not available, or when
 * P2P_E2E_SKIP_DOCKER is set.
 *
 * @internal
 */
final class CredentialScopeTest extends TestCase
{
    private const STACK = __DIR__ . '/credential-scope/compose.yaml';

    private static string $certDir = '';
    private static int $port       = 0;
    private static bool $up        = false;

    public static function setUpBeforeClass(): void
    {
        if (getenv('P2P_E2E_SKIP_DOCKER') !== false && getenv('P2P_E2E_SKIP_DOCKER') !== '') {
            self::markTestSkipped('P2P_E2E_SKIP_DOCKER is set.');
        }
        exec('docker info 2>/dev/null', $out, $code);
        if ($code !== 0) {
            self::markTestSkipped('Docker is not available.');
        }

        self::$certDir = sys_get_temp_dir() . '/p2p-scope-' . bin2hex(random_bytes(4));
        mkdir(self::$certDir, 0700, true);
        self::shell(sprintf(
            'openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=app.test -keyout %s -out %s 2>&1',
            escapeshellarg(self::$certDir . '/key.pem'),
            escapeshellarg(self::$certDir . '/cert.pem'),
        ));
        chmod(self::$certDir . '/key.pem', 0644); // read by nginx inside the container

        $sock = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($sock, false);
        fclose($sock);
        self::$port = (int) substr($name, strrpos($name, ':') + 1);

        self::compose('up -d --wait --wait-timeout 120');
        self::$up = true;

        for ($i = 0; $i < 120; $i++) {
            $health = @file_get_contents('http://127.0.0.1:' . self::$port . '/health', false, stream_context_create(['http' => ['timeout' => 2]]));
            if ($health !== false && str_contains($health, '"up"')) {
                return;
            }
            usleep(500_000);
        }
        self::fail('Gotenberg did not become healthy.');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$up) {
            self::compose('down --volumes --remove-orphans');
        }
        if (self::$certDir !== '') {
            array_map('unlink', glob(self::$certDir . '/*') ?: []);
            @rmdir(self::$certDir);
        }
    }

    private static function compose(string $args): string
    {
        return self::shell(sprintf(
            'P2P_SCOPE_CERT_DIR=%s P2P_SCOPE_GOTENBERG_PORT=%d docker compose -f %s %s 2>&1',
            escapeshellarg(self::$certDir),
            self::$port,
            escapeshellarg(self::STACK),
            $args,
        ));
    }

    private static function shell(string $command): string
    {
        exec($command, $out, $code);
        if ($code !== 0) {
            throw new RuntimeException("Command failed ($code): " . implode("\n", $out));
        }

        return implode("\n", $out);
    }

    /** @return list<string> the target's log lines since the last call */
    private function takeLog(): array
    {
        $log = self::compose('exec -T target sh -c "cat /tmp/creds.log; : > /tmp/creds.log"');

        return array_values(array_filter(explode("\n", $log), static fn (string $l): bool => str_contains($l, ' auth=[')));
    }

    private function render(?Credentials $credentials, string $url = 'https://app.test/page'): string
    {
        $renderer = new Renderer(new RendererConfig('http://127.0.0.1:' . self::$port, renderTimeout: 30, transferTimeout: 30));
        // Gotenberg resolves the host itself on the Docker network; the policy
        // only needs an answer that is not loopback or metadata.
        $policy = new UrlPolicy(['^https://app\.test/.*$'], false, static fn (): array => ['93.184.216.34']);
        $pdf    = '';
        $renderer->streamUrl(
            $url,
            $policy,
            new RenderOptions(waitFor: RenderOptions::WAIT_IDLE),
            static function (): void {},
            static function (string $chunk) use (&$pdf): bool { $pdf .= $chunk; return true; },
            'scope-test',
            $credentials,
        );

        return $pdf;
    }

    /**
     * @param list<string> $lines
     *
     * @return array<string, string> "host:port path" => the line
     */
    private static function byRequest(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            [$where, $path] = explode(' ', $line, 3);
            $out[$where . ' ' . $path] = $line;
        }

        return $out;
    }

    public function testCredentialsReachOnlyTheTargetOrigin(): void
    {
        $this->takeLog();
        $pdf = $this->render(Credentials::fromArray([
            'headers' => ['Authorization' => 'Bearer scope-s3cr3t'],
            'cookies' => [['name' => 'ci_session', 'value' => 'cookie-s3cr3t']],
        ]));
        $this->assertStringStartsWith('%PDF-', $pdf);

        $seen = self::byRequest($this->takeLog());
        $with = 'auth=[Bearer scope-s3cr3t] cookie=[ci_session=cookie-s3cr3t]';

        // The target origin gets both, and the scope suffix is stripped.
        $this->assertStringContainsString($with, $seen['app.test:443 /page'] ?? 'missing /page');
        $this->assertStringContainsString($with, $seen['app.test:443 /img?from=same-origin'] ?? 'missing same-origin');
        $this->assertStringContainsString($with, $seen['app.test:443 /redir'] ?? 'missing /redir');

        // Everything else gets no header. Cookies follow browser rules: host-only,
        // so never a subdomain or another host; the same host on another port does get them.
        foreach (['sub.app.test:443 /img?from=subdomain', 'other.test:443 /img?from=other-host', 'other.test:443 /img?from=redirect-target', 'other.test:443 /xhr?from=fetch'] as $request) {
            $this->assertArrayHasKey($request, $seen, "The page never requested $request");
            $this->assertStringContainsString('auth=[-] cookie=[-]', $seen[$request], $request);
        }
        $this->assertStringContainsString('auth=[-] cookie=[ci_session=cookie-s3cr3t]', $seen['app.test:8443 /img?from=other-port'] ?? 'missing other-port');
    }

    public function testRedirectWithinTheOriginRenders(): void
    {
        $this->assertStringStartsWith('%PDF-', $this->render(null, 'https://app.test/redir-self'));
    }

    public function testRedirectToAnotherOriginFailsInsteadOfPrintingAnErrorPage(): void
    {
        // Gotenberg reports it as the expression failing or as a plain time limit,
        // depending on which deadline fires first. Either way: no PDF.
        try {
            $pdf = $this->render(null, 'https://app.test/redir');
            $this->fail('Rendered a PDF of ' . strlen($pdf) . ' bytes instead of failing.');
        } catch (RendererException $e) {
            $this->assertMatchesRegularExpression('/did not stay on the requested origin|redirected to another host/', $e->getMessage());
        }
    }

    public function testNextRenderStartsWithoutCredentials(): void
    {
        $this->render(Credentials::fromArray(['cookies' => [['name' => 'ci_session', 'value' => 'first-render']]]));
        $this->takeLog();

        $this->render(null);
        $lines = $this->takeLog();

        $this->assertNotEmpty($lines);
        foreach ($lines as $line) {
            $this->assertStringContainsString('auth=[-] cookie=[-]', $line);
        }
    }
}
