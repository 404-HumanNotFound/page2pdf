<?php

declare(strict_types=1);

namespace Page2Pdf\Client\Tests;

use Page2Pdf\Client\ErrorType;
use Page2Pdf\Client\Page2PdfClient;
use Page2Pdf\Client\Transport\CurlTransport;
use Page2Pdf\Client\Transport\Transport;

/**
 * Every client test over the default transport, plus its own settings (CA bundle).
 */
final class CurlTransportTest extends ClientTestCase
{
    protected function transport(): Transport
    {
        return new CurlTransport();
    }

    public function testCurlIsTheDefaultTransport(): void
    {
        $client = new Page2PdfClient(self::$baseUrl, self::KEY, 5);

        $this->assertStringStartsWith('%PDF-', $client->renderHtml('<p>x</p>')->pdf());
    }

    public function testTruncatedBodyNamesCurlsError(): void
    {
        $e = $this->failure(fn () => $this->client()->renderHtml('<p>x</p>', ['filename' => 'truncated.pdf']));

        $this->assertSame(ErrorType::Truncated, $e->type);
        $this->assertStringContainsString('cut short', $e->getMessage());
    }

    public function testUnreadableCaBundleIsAConfigurationError(): void
    {
        $client = new Page2PdfClient(self::$baseUrl, self::KEY, 5, caBundle: '/nonexistent/ca.pem');
        $e      = $this->failure(static fn () => $client->renderHtml('<p>x</p>'));

        $this->assertSame(ErrorType::Configuration, $e->type);
        $this->assertStringContainsString('CA bundle', $e->getMessage());

        $this->assertSame(ErrorType::Configuration, $this->failure(static fn () => $client->health())->type, 'health() throws for misconfiguration');
    }

    public function testReadableCaBundleIsAccepted(): void
    {
        $bundle = tempnam(sys_get_temp_dir(), 'p2p-ca');

        try {
            // Plain http to loopback: the bundle is set on the handle but never used.
            $client = new Page2PdfClient(self::$baseUrl, self::KEY, 5, caBundle: $bundle);
            $this->assertStringStartsWith('%PDF-', $client->renderHtml('<p>x</p>')->pdf());
        } finally {
            unlink($bundle);
        }
    }
}
