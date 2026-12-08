<?php

declare(strict_types=1);

namespace Page2Pdf\Renderer\Tests;

use Page2Pdf\Renderer\Exception\InvalidOptionsException;
use Page2Pdf\Renderer\Exception\RendererUnavailableException;
use Page2Pdf\Renderer\Exception\RenderFailedException;
use Page2Pdf\Renderer\Exception\RenderTimeoutException;
use Page2Pdf\Renderer\Exception\UrlNotAllowedException;
use Page2Pdf\Renderer\Renderer;
use Page2Pdf\Renderer\RendererConfig;
use Page2Pdf\Renderer\RenderOptions;
use Page2Pdf\Renderer\StreamResult;
use Page2Pdf\Renderer\UrlPolicy;
use PHPUnit\Framework\TestCase;

/**
 * Exercises streaming and error mapping against a fake Gotenberg (php -S).
 */
final class RendererTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;
    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr((string) stream_socket_get_name($sock, false), strrpos((string) stream_socket_get_name($sock, false), ':') + 1);
        fclose($sock);

        $cmd = [PHP_BINARY, '-d', 'enable_post_data_reading=0', '-S', '127.0.0.1:' . self::$port, __DIR__ . '/Fixtures/fake-gotenberg.php'];
        self::$server = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        for ($i = 0; $i < 50; $i++) {
            if (@fsockopen('127.0.0.1', self::$port) !== false) {
                return;
            }
            usleep(100_000);
        }
        self::fail('fake Gotenberg did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
    }

    private function renderer(?string $user = null): Renderer
    {
        return new Renderer(new RendererConfig('http://127.0.0.1:' . self::$port, $user, $user !== null ? 'pw' : null, renderTimeout: 10, transferTimeout: 10));
    }

    /** @return array{0: StreamResult, 1: string, 2: list<array{int, ?int}>, 3: int} */
    private function html(string $mode, ?RenderOptions $options = null, array $assets = [], ?Renderer $r = null): array
    {
        $out = '';
        $starts = [];
        $chunks = 0;
        $result = ($r ?? $this->renderer())->streamHtml(
            '<h1>x</h1>',
            $assets,
            $options ?? new RenderOptions(),
            static function (int $s, ?int $len) use (&$starts): void { $starts[] = [$s, $len]; },
            static function (string $c) use (&$out, &$chunks): bool { $out .= $c; $chunks++; return true; },
            $mode,
        );

        return [$result, $out, $starts, $chunks];
    }

    public function testStreamsInChunksWithContentLength(): void
    {
        [$result, $out, $starts, $chunks] = $this->html('ok');
        self::assertTrue($result->isComplete());
        self::assertSame([[200, 8192 * 64 + 9]], $starts);
        self::assertSame(8192 * 64 + 9, strlen($out));
        self::assertStringStartsWith('%PDF', $out);
        self::assertGreaterThan(1, $chunks);
    }

    public function testForwardsOnlySupportedFields(): void
    {
        $opts = new RenderOptions(paper: 'Letter', orientation: 'landscape', headerHtml: '<div>h</div>', footerHtml: '<div>f</div>', waitFor: '#ready');
        [, $out] = $this->html('echo', $opts, ['logo.png' => 'PNGDATA'], $this->renderer('svc'));
        $data = json_decode(substr($out, 9), true);

        self::assertEqualsCanonicalizing(['index.html', 'header.html', 'footer.html', 'logo.png'], $data['files']);
        self::assertSame('true', $data['fields']['landscape']);
        self::assertSame('true', $data['fields']['printBackground']);
        self::assertSame('#ready', $data['fields']['waitForSelector']);
        self::assertSame('50mm', $data['fields']['marginTop']);
        self::assertSame('Letter', $data['fields']['paperSize']);
        self::assertSame('svc', $data['auth']);
        self::assertArrayNotHasKey('cookies', $data['fields']);
        self::assertArrayNotHasKey('extraHttpHeaders', $data['fields']);
    }

    public function testShortBodyIsReportedIncomplete(): void
    {
        [$result] = $this->html('short');
        self::assertSame(StreamResult::LENGTH_MISMATCH, $result->outcome);
    }

    public function testClientAbortStopsTransfer(): void
    {
        $result = $this->renderer()->streamHtml('<p>x</p>', [], new RenderOptions(), static function (): void {}, static fn (): bool => false, 'ok');
        self::assertSame(StreamResult::CLIENT_ABORTED, $result->outcome);
    }

    public function testRenderFailureIsRedacted(): void
    {
        try {
            $this->html('fail400');
            self::fail('expected exception');
        } catch (RenderFailedException $e) {
            self::assertStringNotContainsString('abc123', $e->getMessage());
            self::assertStringContainsString('[redacted]', $e->getMessage());
        }
    }

    public function testTimeout(): void
    {
        $this->expectException(RenderTimeoutException::class);
        $this->html('timeout503');
    }

    public function testBusyIsUnavailable(): void
    {
        $this->expectException(RendererUnavailableException::class);
        $this->html('busy503');
    }

    public function testUnreachable(): void
    {
        $r = new Renderer(new RendererConfig('http://127.0.0.1:1', connectTimeout: 1));
        $this->expectException(RendererUnavailableException::class);
        $r->streamHtml('<p>x</p>', [], new RenderOptions(), static function (): void {}, static fn (): bool => true);
    }

    public function testNothingSentBeforeSuccess(): void
    {
        $started = false;
        try {
            $this->renderer()->streamHtml('<p>x</p>', [], new RenderOptions(), static function () use (&$started): void { $started = true; }, static fn (): bool => true, 'fail400');
        } catch (RenderFailedException) {
        }
        self::assertFalse($started);
    }

    public function testRejectsReservedAssetNames(): void
    {
        $this->expectException(InvalidOptionsException::class);
        $this->html('ok', null, ['index.html' => 'x']);
    }

    public function testUrlModeRequiresAllowList(): void
    {
        $this->expectException(UrlNotAllowedException::class);
        $this->renderer()->streamUrl('https://app.example.com/', new UrlPolicy([]), new RenderOptions(), static function (): void {}, static fn (): bool => true);
    }

    public function testUrlPlaceholderRefusedForUrlRenders(): void
    {
        $this->expectException(InvalidOptionsException::class);
        $this->renderer()->streamUrl(
            'https://app.example.com/',
            new UrlPolicy(['^https://app\.example\.com/.*$'], false, static fn (): array => ['93.184.216.34']),
            new RenderOptions(footerHtml: '<span class="url"></span>'),
            static function (): void {},
            static fn (): bool => true,
        );
    }

    public function testUrlPlaceholderDetection(): void
    {
        self::assertTrue(Renderer::usesUrlPlaceholder('<span class="url"></span>'));
        self::assertTrue(Renderer::usesUrlPlaceholder("<span class='x url'></span>"));
        self::assertTrue(Renderer::usesUrlPlaceholder('<span class=url></span>'));
        self::assertFalse(Renderer::usesUrlPlaceholder('<span class="pageNumber"></span>'));
    }

    public function testHealth(): void
    {
        self::assertTrue($this->renderer()->health()['up']);
        $down = new Renderer(new RendererConfig('http://127.0.0.1:1', connectTimeout: 1));
        self::assertFalse($down->health(1)['up']);
    }
}
