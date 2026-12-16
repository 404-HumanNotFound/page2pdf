<?php

declare(strict_types=1);

namespace Page2Pdf\Client\Tests;

use Closure;
use Page2Pdf\Client\Capabilities;
use Page2Pdf\Client\ErrorType;
use Page2Pdf\Client\Page2PdfClient;
use Page2Pdf\Client\Page2PdfException;
use Page2Pdf\Client\RenderResult;
use Page2Pdf\Client\RetryPolicy;
use Page2Pdf\Client\Transport\Transport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Page2PdfClient against the fake page2pdf, run once per transport (CurlTransportTest,
 * Psr18TransportTest), so both behave the same to a caller.
 */
abstract class ClientTestCase extends TestCase
{
    protected const KEY = FakePage2Pdf::KEY;

    protected static string $baseUrl = '';

    /** @var list<float> waits a RetryPolicy would have made */
    protected array $sleeps = [];

    abstract protected function transport(): Transport;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$baseUrl = FakePage2Pdf::start();
    }

    protected function tearDown(): void
    {
        if (in_array('p2p-failing', stream_get_wrappers(), true)) {
            stream_wrapper_unregister('p2p-failing');
        }
        parent::tearDown();
    }

    /** A client on this test's transport. */
    protected function make(string $baseUrl, ?int $timeout = null, ?Capabilities $capabilities = null, string $key = self::KEY, array $defaults = [], ?RetryPolicy $retry = null): Page2PdfClient
    {
        return new Page2PdfClient($baseUrl, $key, $timeout, null, $defaults, 2, null, $retry, 2, $capabilities, $this->transport());
    }

    protected function client(string $key = self::KEY, array $defaults = [], ?RetryPolicy $retry = null, ?string $baseUrl = null): Page2PdfClient
    {
        return $this->make($baseUrl ?? self::$baseUrl, 5, null, $key, $defaults, $retry);
    }

    /** Retries with waits recorded, not made. */
    protected function retry(int $retries = 2, float $maxDelay = 10, ?array $retryOn = null, ?callable $onRetry = null): RetryPolicy
    {
        return new RetryPolicy($retries, 0.5, $maxDelay, $retryOn, function (float $s): void {
            $this->sleeps[] = $s;
        }, $onRetry);
    }

    /** The request the fake page2pdf received (echo.pdf). */
    protected static function sent(RenderResult $result): array
    {
        return json_decode(substr($result->pdf(), 5), true);
    }

    protected function failure(callable $call): Page2PdfException
    {
        try {
            $call();
        } catch (Page2PdfException $e) {
            return $e;
        }
        $this->fail('Expected Page2PdfException');
    }

    // --- Rendering ----------------------------------------------------------------------------

    public function testRenderHtmlReturnsAResultWithThePdf(): void
    {
        $result = $this->client()->renderHtml('<p>Invoice</p>');

        $this->assertStringStartsWith('%PDF-', $result->pdf());
        $this->assertFalse($result->isStreamed());
        $this->assertSame(strlen($result->pdf), $result->bytes);
        $this->assertSame(1, $result->attempts);
    }

    public function testRequestCarriesKeyOptionsDefaultsAndBase64Assets(): void
    {
        $sent = self::sent($this->client(defaults: ['paper' => 'A4', 'margins' => ['top' => '50mm']])
            ->renderHtml('<img src="logo.png">', ['filename' => 'echo.pdf', 'orientation' => 'landscape', 'bogus' => 1], ['logo.png' => "\x89PNG"]));

        $this->assertSame(['type' => 'html', 'html' => '<img src="logo.png">', 'assets' => ['logo.png' => base64_encode("\x89PNG")]], $sent['source']);
        $this->assertSame(['paper' => 'A4', 'margins' => ['top' => '50mm'], 'filename' => 'echo.pdf', 'orientation' => 'landscape'], $sent['options']);
    }

    public function testDefaultsAreMergedSettingBySetting(): void
    {
        $client = $this->client(defaults: [
            'paper'   => 'A4',
            'margins' => ['top' => '50mm', 'bottom' => '20mm', 'left' => '10mm', 'right' => '10mm'],
        ]);

        $sent = self::sent($client->renderHtml('<p>x</p>', ['filename' => 'echo.pdf', 'margins' => ['top' => '30mm']]));
        $this->assertSame(['top' => '30mm', 'bottom' => '20mm', 'left' => '10mm', 'right' => '10mm'], $sent['options']['margins']);

        // null drops a default, so page2pdf's own applies.
        $sent = self::sent($client->renderHtml('<p>x</p>', ['filename' => 'echo.pdf', 'paper' => null, 'margins' => ['left' => null]]));
        $this->assertArrayNotHasKey('paper', $sent['options']);
        $this->assertSame(['top' => '50mm', 'bottom' => '20mm', 'right' => '10mm'], $sent['options']['margins']);
    }

    public function testRenderUrlSendsUrlSource(): void
    {
        $sent = self::sent($this->client()->renderUrl('https://app.example.com/print/1?t=x', ['filename' => 'echo.pdf']));

        $this->assertSame(['type' => 'url', 'url' => 'https://app.example.com/print/1?t=x'], $sent['source']);
    }

    public function testRenderUrlForwardsCredentials(): void
    {
        $credentials = [
            'headers' => ['Authorization' => 'Bearer user-s3cr3t'],
            'cookies' => [['name' => 'ci_session', 'value' => 'abc', 'path' => '/']],
        ];
        $sent = self::sent($this->client()->renderUrl('https://app.example.com/print/1', ['filename' => 'echo.pdf'], $credentials));

        $this->assertSame(['type' => 'url', 'url' => 'https://app.example.com/print/1', 'credentials' => $credentials], $sent['source']);
    }

    public function testEmptyCredentialPartsAreNotSent(): void
    {
        $sent = self::sent($this->client()->renderUrl('https://app.example.com/print/1', ['filename' => 'echo.pdf'], ['headers' => [], 'cookies' => []]));
        $this->assertArrayNotHasKey('credentials', $sent['source']);

        $sent = self::sent($this->client()->renderUrl('https://app.example.com/print/1', ['filename' => 'echo.pdf'], ['headers' => ['Authorization' => 'Bearer t']]));
        $this->assertSame(['headers' => ['Authorization' => 'Bearer t']], $sent['source']['credentials']);
    }

    public static function malformedCredentials(): iterable
    {
        yield 'unknown part'      => [['header' => ['Authorization' => 'Bearer s3cr3t']]];
        yield 'headers as list'   => [['headers' => ['Bearer s3cr3t']]];
        yield 'header not string' => [['headers' => ['X-Id' => 42]]];
        yield 'header newline'    => [['headers' => ['Authorization' => "Bearer s3cr3t\r\nX-Evil: 1"]]];
        yield 'cookies as map'    => [['cookies' => ['ci_session' => 's3cr3t']]];
        yield 'cookie no value'   => [['cookies' => [['name' => 'ci_session']]]];
        yield 'cookie extra key'  => [['cookies' => [['name' => 'ci_session', 'value' => 's3cr3t', 'domain' => 'evil.example']]]];
    }

    #[DataProvider('malformedCredentials')]
    public function testMalformedCredentialsFailBeforeAnyRequestWithoutQuotingValues(array $credentials): void
    {
        // An unreachable port: reaching the network would give a different error.
        $e = $this->failure(fn () => $this->make('http://127.0.0.1:1', 2)->renderUrl('https://app.example.com/', [], $credentials));

        $this->assertStringContainsString('redential', $e->getMessage());
        $this->assertStringNotContainsString('s3cr3t', $e->getMessage());
        $this->assertNull($e->status);
        $this->assertSame(ErrorType::InvalidArgument, $e->type);
    }

    // --- Request ID and filename ----------------------------------------------------------------

    public function testResultCarriesRequestIdAndFilename(): void
    {
        $result = $this->client()->renderHtml('<p>x</p>', ['filename' => 'echo.pdf'], [], 'inv-42.print:1');

        $this->assertSame('inv-42.print:1', $result->requestId);
        $this->assertSame('inv-42.print:1', $result->sentRequestId);
        $this->assertTrue($result->requestIdMatches());
        $this->assertSame('echo.pdf', $result->filename);
    }

    public function testGeneratedRequestIdIsEchoed(): void
    {
        $result = $this->client()->renderHtml('<p>x</p>', ['filename' => 'echo.pdf']);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $result->requestId);
        $this->assertTrue($result->requestIdMatches());
    }

    public function testFilenamePrefersTheUtf8Form(): void
    {
        $this->assertSame('Invoice £.pdf', $this->client()->renderHtml('<p>x</p>', ['filename' => 'named.pdf'])->filename);
    }

    public function testUnsafeFilenameIsDropped(): void
    {
        $this->assertNull($this->client()->renderHtml('<p>x</p>', ['filename' => 'unsafe.pdf'])->filename);
    }

    public function testUnsafeResponseRequestIdFallsBackToTheOneSent(): void
    {
        $result = $this->client()->renderHtml('<p>x</p>', ['filename' => 'badid.pdf'], [], 'mine-1');

        $this->assertSame('mine-1', $result->requestId);
    }

    public function testInvalidRequestIdIsRefusedBeforeSending(): void
    {
        $e = $this->failure(fn () => $this->make('http://127.0.0.1:1', 2)->renderHtml('<p>x</p>', [], [], "id\r\nX-Evil: 1"));

        $this->assertSame(ErrorType::InvalidArgument, $e->type);
        $this->assertNull($e->status);
    }

    // --- Sink -----------------------------------------------------------------------------------

    public function testPdfIsStreamedToASink(): void
    {
        $sink   = fopen('php://temp', 'w+b');
        $result = $this->client()->renderHtml('<p>x</p>', ['filename' => 'big.pdf'], [], null, $sink);

        $this->assertTrue($result->isStreamed());
        $this->assertNull($result->pdf);
        rewind($sink);
        $written = stream_get_contents($sink);
        $this->assertStringStartsWith('%PDF-1.7', $written);
        $this->assertSame($result->bytes, strlen($written));
        $this->assertSame($result->contentLength, strlen($written));

        $this->assertSame(ErrorType::InvalidArgument, $this->failure(static fn () => $result->pdf())->type);
    }

    public function testErrorBodiesNeverReachTheSink(): void
    {
        $sink = fopen('php://temp', 'w+b');
        $e    = $this->failure(fn () => $this->client()->renderHtml('<p>x</p>', ['filename' => 'busy.pdf'], [], null, $sink));

        $this->assertSame(503, $e->status);
        $this->assertSame(0, fstat($sink)['size']);
    }

    public function testNonPdfIsNotWrittenToTheSink(): void
    {
        $sink = fopen('php://temp', 'w+b');
        $e    = $this->failure(fn () => $this->client()->renderHtml('<p>x</p>', ['filename' => 'notpdf.pdf'], [], null, $sink));

        $this->assertSame(ErrorType::NotPdf, $e->type);
        $this->assertSame(0, fstat($sink)['size']);
    }

    public function testTruncatedStreamIsAnErrorAndIsNotRetried(): void
    {
        $sink = fopen('php://temp', 'w+b');
        $e    = $this->failure(fn () => $this->client(retry: $this->retry(retryOn: [ErrorType::Truncated]))
            ->renderHtml('<p>x</p>', ['filename' => 'truncated.pdf'], [], null, $sink));

        $this->assertSame(ErrorType::Truncated, $e->type);
        $this->assertSame(1, $e->attempts, 'part of the PDF is already in the sink');
        $this->assertSame([], $this->sleeps);
    }

    public function testSinkWriteFailureStopsTheTransfer(): void
    {
        stream_wrapper_register('p2p-failing', FailingStream::class);
        $sink = fopen('p2p-failing://sink', 'wb');

        $e = $this->failure(fn () => $this->client()->renderHtml('<p>x</p>', ['filename' => 'big.pdf'], [], null, $sink));

        $this->assertSame(ErrorType::SinkWriteFailed, $e->type);
    }

    public function testReadOnlySinkIsRefused(): void
    {
        $sink = fopen(__FILE__, 'rb');

        $this->assertSame(ErrorType::InvalidArgument, $this->failure(fn () => $this->client()->renderHtml('<p>x</p>', [], [], null, $sink))->type);
        $this->assertSame(ErrorType::InvalidArgument, $this->failure(fn () => $this->client()->renderHtml('<p>x</p>', [], [], null, 'php://stdout'))->type);
    }

    // --- Errors ---------------------------------------------------------------------------------

    public function testWrongKeyIsA401WithProblemDetailAndNoKeyInMessage(): void
    {
        $key = 'p2p_wrongKeyId001_' . str_repeat('x', 43);
        $e   = $this->failure(fn () => $this->client($key)->renderHtml('<p>x</p>', [], [], 'req-123'));

        $this->assertSame(401, $e->status);
        $this->assertSame(ErrorType::Unauthorized, $e->type);
        $this->assertSame('urn:page2pdf:problem:unauthorized', $e->problemType);
        $this->assertSame('The API key is missing, unknown or disabled.', $e->detail);
        $this->assertSame('req-123', $e->requestId);
        $this->assertStringContainsString('missing, unknown or disabled', $e->getMessage());
        $this->assertStringNotContainsString($key, $e->getMessage());
        $this->assertFalse($e->isTransient());
    }

    public function testBusyIsTransientWithRetryAfter(): void
    {
        $e = $this->failure(fn () => $this->client()->renderHtml('<p>x</p>', ['filename' => 'busy.pdf']));

        $this->assertSame(503, $e->status);
        $this->assertSame(ErrorType::Unavailable, $e->type);
        $this->assertSame(5, $e->retryAfter);
        $this->assertTrue($e->isTransient());
    }

    public function testProblemTypeWinsOverStatus(): void
    {
        $e = $this->failure(fn () => $this->client()->renderHtml('<p>x</p>', ['filename' => 'typed.pdf']));

        $this->assertSame(400, $e->status);
        $this->assertSame(ErrorType::RenderFailed, $e->type);
    }

    public function testNonJsonErrorPageIsTypedByStatusWithoutItsBody(): void
    {
        $e = $this->failure(fn () => $this->client()->renderHtml('<p>x</p>', ['filename' => 'html502.pdf']));

        $this->assertSame(502, $e->status);
        $this->assertSame(ErrorType::RendererError, $e->type);
        $this->assertNull($e->problemType);
        $this->assertStringNotContainsString('upstream', $e->getMessage());
        $this->assertTrue($e->isTransient());
    }

    public function testUnexpectedSuccessStatusIsAnError(): void
    {
        $this->assertSame(ErrorType::UnexpectedResponse, $this->failure(fn () => $this->client()->renderHtml('<p>x</p>', ['filename' => 'nocontent.pdf']))->type);
    }

    public function testTruncatedBodyIsAnError(): void
    {
        $e = $this->failure(fn () => $this->client()->renderHtml('<p>x</p>', ['filename' => 'truncated.pdf']));

        $this->assertSame(ErrorType::Truncated, $e->type);
    }

    public function testNonPdfBodyIsAnError(): void
    {
        $this->assertSame(ErrorType::NotPdf, $this->failure(fn () => $this->client()->renderHtml('<p>x</p>', ['filename' => 'notpdf.pdf']))->type);
    }

    public function testUnreachableIsAConnectionFailure(): void
    {
        $e = $this->failure(fn () => $this->client(baseUrl: 'http://127.0.0.1:1')->renderHtml('<p>x</p>'));

        $this->assertSame(ErrorType::ConnectionFailed, $e->type);
        $this->assertNull($e->status);
        $this->assertTrue($e->isTransient());
    }

    public function testMissingKeyFailsBeforeAnyRequest(): void
    {
        $e = $this->failure(fn () => $this->client('')->renderHtml('<p>x</p>'));

        $this->assertSame(ErrorType::Configuration, $e->type);
        $this->assertStringContainsString('API key is not configured', $e->getMessage());
    }

    public function testPlainHttpToANonLoopbackHostIsRefused(): void
    {
        $e = $this->failure(fn () => $this->make('http://pdf.example.com')->renderHtml('<p>x</p>'));

        $this->assertSame(ErrorType::Configuration, $e->type);
        $this->assertStringContainsString('must use https', $e->getMessage());
    }

    public function testErrorTypeMapping(): void
    {
        $this->assertSame(ErrorType::RateLimited, ErrorType::fromProblemUrn('urn:page2pdf:problem:rate-limited'));
        $this->assertNull(ErrorType::fromProblemUrn('urn:page2pdf:problem:timeout'), 'client-side types are never taken from a server');
        $this->assertNull(ErrorType::fromProblemUrn('about:blank'));
        $this->assertSame(ErrorType::ServerError, ErrorType::fromStatus(507));
        $this->assertSame(ErrorType::InvalidRequest, ErrorType::fromStatus(418));
        $this->assertSame(ErrorType::UnexpectedResponse, ErrorType::fromStatus(302));
    }

    // --- Retries --------------------------------------------------------------------------------

    public function testNoRetriesByDefault(): void
    {
        $e = $this->failure(fn () => $this->client()->renderHtml('<p>x</p>', ['filename' => 'flaky.pdf'], [], 'flaky-' . bin2hex(random_bytes(6))));

        $this->assertSame(ErrorType::Unavailable, $e->type);
        $this->assertSame(1, $e->attempts);
    }

    public function testTransientFailureIsRetriedAfterRetryAfter(): void
    {
        $calls  = [];
        $retry  = $this->retry(onRetry: static function (Page2PdfException $e, int $attempt, float $delay) use (&$calls): void {
            $calls[] = [$e->type, $attempt, $delay];
        });
        $id     = 'flaky-' . bin2hex(random_bytes(6));
        $result = $this->client(retry: $retry)->renderHtml('<p>x</p>', ['filename' => 'flaky.pdf'], [], $id);

        $this->assertSame(2, $result->attempts);
        $this->assertSame($id, $result->requestId, 'retries keep the request ID');
        $this->assertSame([1.0], $this->sleeps);
        $this->assertSame([[ErrorType::Unavailable, 1, 1.0]], $calls);
    }

    public function testRetryAfterOverTheCapIsNotWaitedFor(): void
    {
        $e = $this->failure(fn () => $this->client(retry: $this->retry(maxDelay: 10))->renderHtml('<p>x</p>', ['filename' => 'slowretry.pdf']));

        $this->assertSame(ErrorType::RateLimited, $e->type);
        $this->assertSame(60, $e->retryAfter);
        $this->assertSame(1, $e->attempts);
        $this->assertSame([], $this->sleeps);
    }

    public function testConnectionFailuresAreRetriedWithBackoff(): void
    {
        $e = $this->failure(fn () => $this->client(retry: $this->retry(2), baseUrl: 'http://127.0.0.1:1')->renderHtml('<p>x</p>'));

        $this->assertSame(ErrorType::ConnectionFailed, $e->type);
        $this->assertSame(3, $e->attempts);
        $this->assertCount(2, $this->sleeps);
        $this->assertGreaterThanOrEqual(0.5, $this->sleeps[0]);
        $this->assertLessThanOrEqual(0.625, $this->sleeps[0]);
        $this->assertGreaterThanOrEqual(1.0, $this->sleeps[1]);
        $this->assertLessThanOrEqual(1.25, $this->sleeps[1]);
    }

    public function testPermanentFailuresAreNeverRetried(): void
    {
        $e = $this->failure(fn () => $this->client('p2p_wrongKeyId001_' . str_repeat('x', 43), retry: $this->retry())->renderHtml('<p>x</p>'));

        $this->assertSame(ErrorType::Unauthorized, $e->type);
        $this->assertSame(1, $e->attempts);
        $this->assertSame([], $this->sleeps);
    }

    // --- Health ---------------------------------------------------------------------------------

    public function testHealthUp(): void
    {
        $health = $this->client()->health();

        $this->assertTrue($health->isUp());
        $this->assertSame('ok', $health->status);
        $this->assertSame('up', $health->renderer);
        $this->assertSame(200, $health->httpStatus);
        $this->assertNull($health->error);
    }

    public function testHealthDegradedIsReportedNotThrown(): void
    {
        $health = $this->client(baseUrl: self::$baseUrl . '/degraded')->health();

        $this->assertFalse($health->isUp());
        $this->assertSame('degraded', $health->status);
        $this->assertSame('down', $health->renderer);
        $this->assertSame(503, $health->httpStatus);
        $this->assertSame(ErrorType::Unavailable, $health->error->type);
        $this->assertSame('unavailable', $health->toArray()['errorType']);
    }

    public function testHealthGarbageIsReportedNotThrown(): void
    {
        $health = $this->client(baseUrl: self::$baseUrl . '/garbage')->health();

        $this->assertFalse($health->isUp());
        $this->assertSame(200, $health->httpStatus);
        $this->assertSame(ErrorType::UnexpectedResponse, $health->error->type);
    }

    public function testHealthUnreachableIsReportedNotThrown(): void
    {
        $health = $this->client(baseUrl: 'http://127.0.0.1:1')->health();

        $this->assertFalse($health->isUp());
        $this->assertNull($health->httpStatus);
        $this->assertSame(ErrorType::ConnectionFailed, $health->error->type);
    }

    public function testHealthThrowsOnlyForMisconfiguration(): void
    {
        $e = $this->failure(fn () => $this->make('')->health());

        $this->assertSame(ErrorType::Configuration, $e->type);
    }

    // --- Capabilities ---------------------------------------------------------------------------

    /** The fake page2pdf's capabilities document, optionally changed. */
    private function capsDoc(array $changes = []): array
    {
        return array_replace_recursive($this->client()->capabilities()->toArray(), $changes);
    }

    /** A client that can't reach anything, so a request that isn't pre-checked fails as connection-failed. */
    private function offline(array $changes = []): Page2PdfClient
    {
        return $this->make('http://127.0.0.1:1', 2, Capabilities::fromArray($this->capsDoc($changes)));
    }

    public function testCapabilitiesAreFetchedAndValidated(): void
    {
        $caps = $this->client()->capabilities();

        $this->assertSame(1, $caps->version);
        $this->assertSame(10, $caps->int('credentials.maxHeaders'));
        $this->assertSame(['Authorization'], $caps->names('key.credentialHeaders'));
        $this->assertTrue($caps->get('key.allowCredentials'));
        $this->assertSame(45, $caps->suggestedTimeout());
        $this->assertSame(Capabilities::CHARSETS['rfc9110-token'], $caps->charset('credentials.nameCharset'));
        $this->assertEquals($caps, Capabilities::fromArray($caps->toArray()), 'toArray() round-trips for caching');
    }

    public function testCapabilitiesNeedTheKey(): void
    {
        $e = $this->failure(fn () => $this->client('p2p_wrongKeyId001_' . str_repeat('x', 43))->capabilities());

        $this->assertSame(ErrorType::Unauthorized, $e->type);
    }

    public function testUnsupportedOrGarbledCapabilitiesAreRefused(): void
    {
        $this->assertSame(ErrorType::UnexpectedResponse, $this->failure(fn () => $this->client(baseUrl: self::$baseUrl . '/v2')->capabilities())->type);
        $this->assertSame(ErrorType::UnexpectedResponse, $this->failure(fn () => $this->client(baseUrl: self::$baseUrl . '/garbage')->capabilities())->type);
        $this->assertSame(ErrorType::UnexpectedResponse, $this->failure(static fn () => Capabilities::fromArray(['version' => '1']))->type);
    }

    public function testInvalidFieldsAreDroppedNotTrusted(): void
    {
        $caps = Capabilities::fromArray([
            'version'     => 1,
            'requestId'   => ['charset' => '/.*/'],
            'assets'      => ['max' => -1, 'nameCharset' => 'alnum._-'],
            'credentials' => ['maxHeaders' => 'ten', 'refusedHeaders' => ['a' => 'host'], 'refusedHeaderPrefixes' => ["x-\n"]],
            'key'         => ['allowCredentials' => 'yes'],
        ]);

        $this->assertNull($caps->charset('requestId.charset'), 'an unknown charset name is never a pattern');
        $this->assertNull($caps->int('assets.max'));
        $this->assertNotNull($caps->charset('assets.nameCharset'));
        $this->assertNull($caps->int('credentials.maxHeaders'));
        $this->assertNull($caps->names('credentials.refusedHeaders'));
        $this->assertNull($caps->names('credentials.refusedHeaderPrefixes'));
        $this->assertNull($caps->get('key.allowCredentials'));
    }

    public static function refusedBeforeSending(): iterable
    {
        $html = static fn (array $options = [], array $assets = []) => static fn (Page2PdfClient $c) => $c->renderHtml('<p>x</p>', $options, $assets);
        $url  = static fn (array $credentials) => static fn (Page2PdfClient $c) => $c->renderUrl('https://app.example.com/', [], $credentials);

        yield 'too many assets'      => [$html([], array_fill_keys(array_map(static fn ($i) => "a$i.png", range(1, 101)), 'x')), ErrorType::InvalidRequest];
        yield 'reserved asset name'  => [$html([], ['index.html' => 'x']), ErrorType::InvalidRequest];
        yield 'asset name first'     => [$html([], ['-logo.png' => 'x']), ErrorType::InvalidRequest];
        yield 'asset name charset'   => [$html([], ['logo png' => 'x']), ErrorType::InvalidRequest];
        yield 'paper'                => [$html(['paper' => 'A5']), ErrorType::InvalidRequest];
        yield 'margin unit'          => [$html(['margins' => ['top' => '2em']]), ErrorType::InvalidRequest];
        yield 'margin side'          => [$html(['margins' => ['middle' => '2mm']]), ErrorType::InvalidRequest];
        yield 'filename extension'   => [$html(['filename' => 'invoice.doc']), ErrorType::InvalidRequest];
        yield 'waitFor selector'     => [$html(['waitFor' => str_repeat('a', 257)]), ErrorType::InvalidRequest];
        yield 'refused header'       => [$url(['headers' => ['Cookie' => 'a=b']]), ErrorType::InvalidRequest];
        yield 'refused prefix'       => [$url(['headers' => ['Sec-Fetch-Site' => 'none']]), ErrorType::InvalidRequest];
        yield 'too many headers'     => [$url(['headers' => array_fill_keys(array_map(static fn ($i) => "X-H$i", range(1, 11)), 'v')]), ErrorType::InvalidRequest];
        yield 'header not for key'   => [$url(['headers' => ['X-Api-Key' => 's3cr3t']]), ErrorType::InvalidRequest];
        yield 'cookie not for key'   => [$url(['cookies' => [['name' => 'other', 'value' => 's3cr3t']]]), ErrorType::InvalidRequest];
        yield 'cookie value chars'   => [$url(['cookies' => [['name' => 'ci_session', 'value' => 's3cr3t value']]]), ErrorType::InvalidRequest];
    }

    #[DataProvider('refusedBeforeSending')]
    public function testPreChecksRefuseBeforeSending(Closure $call, ErrorType $type): void
    {
        $e = $this->failure(fn () => $call($this->offline()));

        $this->assertSame($type, $e->type, $e->getMessage());
        $this->assertNull($e->status, 'no request was made');
        $this->assertStringStartsWith('Refused before sending', $e->getMessage());
        $this->assertStringNotContainsString('s3cr3t', $e->getMessage());
    }

    public function testKeyWithoutCredentialPermissionIsRefusedBeforeSending(): void
    {
        $e = $this->failure(fn () => $this->offline(['key' => ['allowCredentials' => false]])
            ->renderUrl('https://app.example.com/', [], ['headers' => ['Authorization' => 'Bearer s3cr3t']]));

        $this->assertSame(ErrorType::TargetNotAllowed, $e->type);
        $this->assertNull($e->status);
    }

    public function testRequestIdAndBodySizeFollowPublishedLimits(): void
    {
        $e = $this->failure(fn () => $this->offline(['requestId' => ['maxLength' => 8]])->renderHtml('<p>x</p>', [], [], 'longer-than-8'));
        $this->assertSame(ErrorType::InvalidRequest, $e->type);

        $e = $this->failure(fn () => $this->offline(['request' => ['maxBodyBytes' => 100]])->renderHtml(str_repeat('x', 200)));
        $this->assertSame(ErrorType::RequestTooLarge, $e->type);
        $this->assertNull($e->status);
    }

    public function testValidRequestPassesThePreChecks(): void
    {
        $client = $this->client();
        $client->useCapabilities($client->capabilities());

        $sent = self::sent($client->renderUrl('https://app.example.com/print/1', ['filename' => 'echo.pdf', 'margins' => ['top' => '0', 'left' => '1.5cm']], [
            'headers' => ['Authorization' => 'Bearer t'],
            'cookies' => [['name' => 'ci_session', 'value' => 'abc123', 'path' => '/']],
        ]));
        $this->assertSame('https://app.example.com/print/1', $sent['source']['url']);

        $this->assertStringStartsWith('%PDF-', $client->renderHtml('<img src="logo.png">', [], ['logo.png' => 'x'])->pdf());
    }

    public function testPublishedValuesNeverLoosenTheClientsOwnChecks(): void
    {
        $client = $this->offline(['credentials' => ['maxHeaders' => 1000, 'nameCharset' => 'anything'], 'requestId' => ['maxLength' => 4096, 'charset' => 'anything']]);

        $e = $this->failure(static fn () => $client->renderUrl('https://app.example.com/', [], ['headers' => ['Authorization' => "Bearer t\r\nX-Evil: 1"]]));
        $this->assertSame(ErrorType::InvalidArgument, $e->type, 'CR/LF is refused by the client itself');

        $e = $this->failure(static fn () => $client->renderHtml('<p>x</p>', [], [], str_repeat('a', 200)));
        $this->assertSame(ErrorType::InvalidArgument, $e->type, 'the built-in request ID rule still applies');
    }

    public function testTimeoutFollowsCapabilitiesUnlessSet(): void
    {
        $auto = $this->make(self::$baseUrl);
        $this->assertSame(Page2PdfClient::DEFAULT_TIMEOUT, $auto->renderTimeout());

        $auto->useCapabilities(Capabilities::fromArray($this->capsDoc(['timeouts' => ['suggestedClientSeconds' => 70]])));
        $this->assertSame(70, $auto->renderTimeout());

        $fixed = $this->make(self::$baseUrl, 20, $auto->currentCapabilities());
        $this->assertSame(20, $fixed->renderTimeout());
    }
}
