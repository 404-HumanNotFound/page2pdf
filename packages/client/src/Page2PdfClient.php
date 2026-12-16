<?php

declare(strict_types=1);

namespace Page2Pdf\Client;

use JsonException;
use Page2Pdf\Client\Transport\CurlTransport;
use Page2Pdf\Client\Transport\Request;
use Page2Pdf\Client\Transport\Transport;
use Page2Pdf\Client\Transport\TransportException;

/**
 * HTTP client for page2pdf: POST /v1/render (HTML or URL) and GET /v1/health.
 *
 * Framework-free and dependency-free (ext-json, ext-mbstring). HTTP goes through a Transport:
 * CurlTransport (ext-curl) by default, or Psr18Transport over any PSR-18 client, or your own.
 *
 * Authentication to page2pdf: an API key, sent as "Authorization: Bearer p2p_<keyId>_<secret>".
 * It's a service credential, minted on the page2pdf host with
 * `php spark page2pdf:create-key <caller-name>`. The pepper stays on the page2pdf host.
 *
 * Authentication to the page being rendered (URL mode only): renderUrl() can pass credentials,
 * headers and/or cookies, that page2pdf forwards to the target URL's origin and nowhere else.
 * The key must allow each name (create-key --credential-header / --credential-cookie). Send the
 * narrowest credential available. HTML mode needs no credentials at all.
 *
 * Output: by default the PDF is held in memory (RenderResult::$pdf). Pass a writable stream as
 * $sink (a file handle, php://temp, php://stdout, ...) to have it written there as it arrives;
 * only a 200 PDF body is ever written to it. If the render fails part-way (truncated, or the
 * sink refuses a write), the sink holds a partial PDF: discard it. No retry is made once
 * anything has been written to the sink.
 *
 * Options: each call's options are merged over the defaults given to the constructor, setting
 * by setting (margins side by side); an option set to null drops the default, so page2pdf's own
 * applies. Keys page2pdf doesn't accept (OPTION_KEYS) are dropped.
 *
 * Capabilities: page2pdf publishes its rules and the key's own policy (GET /v1/capabilities;
 * capabilities()). Given them (useCapabilities(), or the constructor), the client refuses
 * before sending a request page2pdf would refuse (RequestCheck), with the same ErrorType and
 * no status. They only add checks: the client's own are kept, and page2pdf's answer is final.
 *
 * Timeouts: `timeout` null (the default) = page2pdf's suggestedClientSeconds when capabilities
 * are known, else DEFAULT_TIMEOUT. That covers its slot queue wait + render timeout; a shorter
 * timeout gives up before page2pdf can answer 503/504. A number always wins.
 *
 * TLS: verifyTls and caBundle configure the default CurlTransport (see there). With another
 * transport they are ignored: configure TLS on that transport's client. Either way the base URL
 * must be https, except for loopback hosts, since the API key travels with every request.
 *
 * Errors: every failure is a Page2PdfException with an ErrorType. Neither the API key, a
 * credential nor the document is ever put in an exception message.
 */
final class Page2PdfClient
{
    public const VERSION = '3.0.0';

    /** Option keys page2pdf accepts; anything else is a 400 there, so it's dropped here. */
    public const OPTION_KEYS = [
        'paper', 'orientation', 'margins', 'headerHtml', 'footerHtml', 'printBackground', 'waitFor', 'filename',
    ];

    /** X-Request-Id values page2pdf echoes (it replaces anything else with its own). */
    public const REQUEST_ID_PATTERN = '/^[A-Za-z0-9._:-]{1,128}$/D';

    /** Render timeout when none is set and page2pdf hasn't suggested one (its 10 s queue + 30 s render + 5). */
    public const DEFAULT_TIMEOUT = 45;

    /** The most of an error body kept for reading its problem+json. */
    private const MAX_ERROR_BODY = 65_536;

    private readonly string $baseUrl;
    private readonly RetryPolicy $retry;
    private readonly Transport $transport;
    private ?Capabilities $capabilities;

    /**
     * @param string               $baseUrl        e.g. https://pdf.example.com
     * @param string               $apiKey         p2p_<keyId>_<secret>
     * @param int|null             $timeout        seconds for a whole render request (queue + render + transfer);
     *                                             null = page2pdf's suggestion if known, else DEFAULT_TIMEOUT
     * @param bool|null            $verifyTls      default transport only: null = verify, except loopback without a CA bundle
     * @param array<string, mixed> $defaults       render options merged under each call's options
     * @param int                  $connectTimeout seconds to establish the connection
     * @param string|null          $caBundle       default transport only: PEM file of CAs to trust (CURLOPT_CAINFO)
     * @param RetryPolicy|null     $retry          when to retry a failed render; null = never
     * @param int                  $healthTimeout  seconds for a health or capabilities request
     * @param Capabilities|null    $capabilities   page2pdf's published rules, if already known (e.g. cached)
     * @param Transport|null       $transport      how requests are sent; null = CurlTransport($verifyTls, $caBundle)
     */
    public function __construct(
        string $baseUrl,
        #[\SensitiveParameter] private readonly string $apiKey,
        private readonly ?int $timeout = null,
        ?bool $verifyTls = null,
        private readonly array $defaults = [],
        private readonly int $connectTimeout = 10,
        ?string $caBundle = null,
        ?RetryPolicy $retry = null,
        private readonly int $healthTimeout = 5,
        ?Capabilities $capabilities = null,
        ?Transport $transport = null,
    ) {
        $this->baseUrl      = rtrim(trim($baseUrl), '/');
        $this->retry        = $retry ?? RetryPolicy::none();
        $this->capabilities = $capabilities;
        $this->transport    = $transport ?? new CurlTransport($verifyTls, $caBundle);
    }


    /** Use page2pdf's published rules for pre-checks and the timeout; null stops using them. */
    public function useCapabilities(?Capabilities $capabilities): void
    {
        $this->capabilities = $capabilities;
    }

    public function currentCapabilities(): ?Capabilities
    {
        return $this->capabilities;
    }

    /** Seconds a render may take: the set timeout, else page2pdf's suggestion, else DEFAULT_TIMEOUT. */
    public function renderTimeout(): int
    {
        return $this->timeout ?? $this->capabilities?->suggestedTimeout() ?? self::DEFAULT_TIMEOUT;
    }

    /**
     * GET /v1/capabilities: page2pdf's rules and this key's policy. Doesn't change what the
     * client uses; pass the result to useCapabilities() (and cache its toArray()).
     *
     * @throws Page2PdfException typed as for renders; UnexpectedResponse for an answer that
     *                           isn't a capabilities document this client supports
     */
    public function capabilities(): Capabilities
    {
        if ($this->apiKey === '') {
            throw new Page2PdfException('page2pdf API key is not configured.', type: ErrorType::Configuration);
        }

        $response = $this->send('GET', '/v1/capabilities', null, [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Accept'        => 'application/json, application/problem+json',
        ], $this->newRequestId(), $this->healthTimeout);

        if ($response['status'] !== 200) {
            throw self::failure($response, 'page2pdf refused the capabilities request');
        }
        $data = self::decodeJson($response['body']);
        if (! is_array($data) || array_is_list($data)) {
            throw new Page2PdfException('page2pdf capabilities answer was not understood (HTTP 200)', 200, null, 200, $response['requestId'], type: ErrorType::UnexpectedResponse);
        }

        try {
            return Capabilities::fromArray($data);
        } catch (Page2PdfException $e) {
            throw new Page2PdfException($e->getMessage(), 200, null, 200, $response['requestId'], type: $e->type);
        }
    }

    /**
     * Render a self-contained HTML document.
     *
     * @param array<string, mixed>  $options   page2pdf options (see OPTION_KEYS)
     * @param array<string, string> $assets    file name => raw bytes, referenced from the HTML by name
     *                                         (e.g. <img src="logo.png">); base64-encoded here
     * @param string|null           $requestId X-Request-Id to send ([A-Za-z0-9._:-], 1-128); generated if null
     * @param resource|null         $sink      writable stream for the PDF; null = keep it in memory
     *
     * @throws Page2PdfException
     */
    public function renderHtml(string $html, array $options = [], array $assets = [], ?string $requestId = null, $sink = null): RenderResult
    {
        if ($html === '') {
            throw self::invalid('Nothing to render: the HTML is empty.');
        }

        if ($this->capabilities !== null) {
            RequestCheck::assets($this->capabilities, $assets);
        }

        $source = ['type' => 'html', 'html' => $html];
        if ($assets !== []) {
            $source['assets'] = array_map(static fn ($bytes): string => base64_encode((string) $bytes), $assets);
        }

        return $this->render($source, $options, $requestId, $sink);
    }

    /**
     * Render a URL that page2pdf's key policy allows (allowed-targets), optionally as a user.
     *
     * $credentials are forwarded by page2pdf to the target URL's origin only (never to other
     * hosts the page loads from, nor redirect targets), and never logged:
     *   [
     *     'headers' => ['Authorization' => 'Bearer …'],                    // name => value
     *     'cookies' => [['name' => 'ci_session', 'value' => '…', 'path' => '/']], // path optional
     *   ]
     * page2pdf validates them (and refuses names the API key doesn't allow); this client only
     * checks the shape. Credentials are never put in a URL.
     *
     * @param array<string, mixed>                                                                                     $options
     * @param array{headers?: array<string, string>, cookies?: list<array{name: string, value: string, path?: string}>} $credentials
     * @param resource|null                                                                                            $sink
     *
     * @throws Page2PdfException
     */
    public function renderUrl(
        string $url,
        array $options = [],
        #[\SensitiveParameter] array $credentials = [],
        ?string $requestId = null,
        $sink = null,
    ): RenderResult {
        if ($url === '') {
            throw self::invalid('Nothing to render: the URL is empty.');
        }

        $source      = ['type' => 'url', 'url' => $url];
        $credentials = self::normaliseCredentials($credentials);
        if ($this->capabilities !== null) {
            RequestCheck::credentials($this->capabilities, $credentials);
        }
        if ($credentials !== []) {
            $source['credentials'] = $credentials;
        }

        return $this->render($source, $options, $requestId, $sink);
    }

    /**
     * GET /v1/health. No API key is needed. Never throws for page2pdf's answer, or for not
     * getting one: those come back as up = false with a typed error.
     *
     * @throws Page2PdfException only when the client is misconfigured (ErrorType::Configuration)
     */
    public function health(): HealthResult
    {
        $requestId = $this->newRequestId();

        try {
            $response = $this->send('GET', '/v1/health', null, ['Accept' => 'application/json'], $requestId, $this->healthTimeout);
        } catch (Page2PdfException $e) {
            if ($e->type === ErrorType::Configuration) {
                throw $e;
            }

            return new HealthResult(false, httpStatus: $e->status, requestId: $e->requestId, error: $e);
        }

        $data     = self::decodeJson($response['body']);
        $status   = is_array($data) && is_string($data['status'] ?? null) ? $data['status'] : null;
        $renderer = is_array($data) && is_string($data['renderer'] ?? null) ? $data['renderer'] : null;

        $error = null;
        if ($response['status'] !== 200) {
            $error = self::failure($response, 'page2pdf is unhealthy' . ($renderer !== null ? " (renderer {$renderer})" : ''));
        } elseif ($status !== 'ok') {
            $error = new Page2PdfException(
                'page2pdf health answer was not understood (HTTP 200)', 200, null, 200, $response['requestId'],
                type: ErrorType::UnexpectedResponse,
            );
        }

        return new HealthResult(
            $error === null,
            $status,
            $renderer,
            $response['status'],
            $response['requestId'],
            $error,
            $response['durationMs'],
        );
    }

    /**
     * @param array<string, mixed> $source
     * @param array<string, mixed> $options
     * @param resource|null        $sink
     */
    private function render(array $source, array $options, ?string $requestId, $sink): RenderResult
    {
        if ($this->apiKey === '') {
            throw new Page2PdfException('page2pdf API key is not configured.', type: ErrorType::Configuration);
        }
        if ($requestId !== null && preg_match(self::REQUEST_ID_PATTERN, $requestId) !== 1) {
            throw self::invalid('The request ID must be 1 to 128 letters, digits, dots, colons, dashes or underscores.');
        }
        if ($sink !== null) {
            self::assertWritableStream($sink);
        }
        if ($requestId !== null && $this->capabilities !== null) {
            RequestCheck::requestId($this->capabilities, $requestId);
        }
        $requestId ??= $this->newRequestId();

        $options = array_intersect_key(self::mergeOptions($this->defaults, $options), array_flip(self::OPTION_KEYS));
        if ($this->capabilities !== null) {
            RequestCheck::options($this->capabilities, $options);
        }
        $payload = ['source' => $source];
        if ($options !== []) {
            $payload['options'] = $options;
        }

        try {
            $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $e) {
            throw new Page2PdfException('Render request could not be encoded as JSON: ' . $e->getMessage(), 0, $e, type: ErrorType::InvalidArgument);
        }
        unset($payload, $source);
        if ($this->capabilities !== null) {
            RequestCheck::bodySize($this->capabilities, strlen($body));
        }

        $headers = [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Content-Type'  => 'application/json',
            'Accept'        => 'application/pdf, application/problem+json',
        ];

        for ($attempt = 1; ; $attempt++) {
            $written = false;

            try {
                return $this->renderOnce($body, $headers, $requestId, $sink, $attempt, $written);
            } catch (Page2PdfException $e) {
                $delay = $written ? null : $this->retry->delayFor($e, $attempt);
                if ($delay === null) {
                    throw $attempt > 1 ? $e->withAttempts($attempt) : $e;
                }
                $this->retry->notify($e, $attempt, $delay);
                $this->retry->wait($delay);
            }
        }
    }

    /**
     * @param array<string, string> $headers
     * @param resource|null         $sink
     */
    private function renderOnce(string $body, array $headers, string $requestId, $sink, int $attempt, bool &$written): RenderResult
    {
        $response = $this->send('POST', '/v1/render', $body, $headers, $requestId, $this->renderTimeout(), $sink, $written);

        if ($response['status'] !== 200) {
            throw self::failure($response, 'page2pdf refused the render');
        }

        // page2pdf streams: a body shorter than Content-Length means the render broke mid-way.
        $length = $response['headers']['content-length'] ?? null;
        $length = $length !== null && ctype_digit($length) ? (int) $length : null;
        if ($length !== null && $length !== $response['bytes']) {
            throw self::failure($response, sprintf('page2pdf sent %d of %d bytes', $response['bytes'], $length), ErrorType::Truncated);
        }
        $isPdf = $sink === null ? str_starts_with($response['body'], '%PDF-') : $response['pdfChecked'];
        if (! $isPdf) {
            throw self::failure($response, 'page2pdf returned something that is not a PDF', ErrorType::NotPdf);
        }

        return new RenderResult(
            $response['requestId'],
            $requestId,
            self::filenameFrom($response['headers']['content-disposition'] ?? null),
            $response['bytes'],
            $length,
            $response['durationMs'],
            $attempt,
            $sink === null ? $response['body'] : null,
        );
    }

    /**
     * Shape check only (page2pdf enforces the rules); empty parts are dropped. Errors name the
     * field, never a value.
     *
     * @return array<string, mixed>
     */
    private static function normaliseCredentials(#[\SensitiveParameter] array $credentials): array
    {
        $unknown = array_diff(array_map('strval', array_keys($credentials)), ['headers', 'cookies']);
        if ($unknown !== []) {
            throw self::invalid('Credentials accept only "headers" and "cookies".');
        }

        $out     = [];
        $headers = $credentials['headers'] ?? [];
        if (! is_array($headers) || ($headers !== [] && array_is_list($headers))) {
            throw self::invalid('Credential headers must be an array of name => value.');
        }
        foreach ($headers as $name => $value) {
            if (! is_string($value) || preg_match('/[\r\n\0]/', $value) === 1) {
                throw self::invalid('Credential header "' . preg_replace('/[^A-Za-z0-9_-]/', '?', (string) $name) . '" must be a single-line string.');
            }
        }
        if ($headers !== []) {
            $out['headers'] = $headers;
        }

        $cookies = $credentials['cookies'] ?? [];
        if (! is_array($cookies) || ! array_is_list($cookies)) {
            throw self::invalid('Credential cookies must be a list of [name, value, path?] arrays.');
        }
        foreach ($cookies as $i => $cookie) {
            if (! is_array($cookie) || ! is_string($cookie['name'] ?? null) || ! is_string($cookie['value'] ?? null)
                || (isset($cookie['path']) && ! is_string($cookie['path']))
                || array_diff(array_keys($cookie), ['name', 'value', 'path']) !== []) {
                throw self::invalid("Credential cookie #$i must have a string name and value, and optionally a path.");
            }
        }
        if ($cookies !== []) {
            $out['cookies'] = $cookies;
        }

        return $out;
    }

    /**
     * Each option over its default; nested objects (margins) key by key; null drops the default.
     *
     * @param array<string, mixed> $defaults
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private static function mergeOptions(array $defaults, array $options): array
    {
        foreach ($options as $key => $value) {
            if ($value === null) {
                unset($defaults[$key]);
            } elseif (is_array($value) && $value !== [] && ! array_is_list($value)
                && is_array($defaults[$key] ?? null) && ! array_is_list($defaults[$key])) {
                $defaults[$key] = self::mergeOptions($defaults[$key], $value);
            } else {
                $defaults[$key] = $value;
            }
        }

        return $defaults;
    }

    /**
     * One request through the transport. The rules that hold whatever the transport live here:
     * the error-body cap, the PDF check before anything reaches the sink, and the sink writes.
     *
     * @param array<string, string> $headers name => value
     * @param resource|null         $sink    receives a 200 body; error bodies are never written to it
     * @param bool                  $written set once anything has been written to the sink (also when this throws)
     *
     * @return array{status: int, headers: array<string, string>, body: string, bytes: int, requestId: string, durationMs: int, pdfChecked: bool}
     */
    private function send(string $method, string $path, ?string $body, #[\SensitiveParameter] array $headers, string $requestId, int $timeout, $sink = null, bool &$written = false): array
    {
        $this->assertEndpoint($requestId);
        $timeout = max(1, $timeout);

        $request = new Request(
            $method,
            $this->baseUrl . $path,
            $headers + ['X-Request-Id' => $requestId, 'User-Agent' => 'page2pdf-php-client/' . self::VERSION],
            $body,
            $timeout,
            min(max(1, $this->connectTimeout), $timeout),
        );

        $state = [
            'status'     => 0,
            'headers'    => [],
            'body'       => '',
            'bytes'      => 0,
            'head'       => '',      // sink mode: the first bytes, held until they prove to be a PDF
            'pdfChecked' => false,
            'written'    => false,
            'abort'      => null,    // ErrorType that made the chunk callback stop the transfer
        ];

        $onResponse = static function (int $status, array $headers) use (&$state): void {
            $state['status']  = $status;
            $state['headers'] = $headers;
        };

        $onChunk = static function (string $data) use (&$state, $sink): bool {
            $state['bytes'] += strlen($data);

            if ($state['status'] !== 200) {
                // An error body: keep enough to read its problem+json.
                $room = self::MAX_ERROR_BODY - strlen($state['body']);
                if ($room > 0) {
                    $state['body'] .= substr($data, 0, $room);
                }

                return true;
            }
            if ($sink === null) {
                $state['body'] .= $data;

                return true;
            }

            if (! $state['pdfChecked']) {
                $state['head'] .= $data;
                if (strlen($state['head']) < 5) {
                    return true;
                }
                if (! str_starts_with($state['head'], '%PDF-')) {
                    $state['abort'] = ErrorType::NotPdf;

                    return false;
                }
                $state['pdfChecked'] = true;
                $data                = $state['head'];
                $state['head']       = '';
            }

            if (! self::writeAll($sink, $data)) {
                $state['abort'] = ErrorType::SinkWriteFailed;

                return false;
            }
            $state['written'] = true;

            return true;
        };

        try {
            $response = $this->transport->send($request, $onResponse, $onChunk);
        } catch (TransportException $e) {
            $written = $state['written'];

            throw new Page2PdfException(
                $e->getMessage(), 0, $e, $state['status'] ?: null, self::responseId($state['headers'], $requestId), type: $e->type,
            );
        }
        $written    = $state['written'];
        $responseId = self::responseId($response->headers, $requestId);

        if ($state['abort'] !== null) {
            $message = $state['abort'] === ErrorType::NotPdf
                ? 'page2pdf returned something that is not a PDF'
                : 'The PDF could not be written to the sink';

            throw new Page2PdfException($message, 0, null, $response->status ?: null, $responseId, type: $state['abort']);
        }

        return [
            'status'     => $response->status,
            'headers'    => $response->headers,
            'body'       => $state['body'],
            'bytes'      => $state['bytes'],
            'requestId'  => $responseId,
            'durationMs' => $response->durationMs,
            'pdfChecked' => $state['pdfChecked'],
        ];
    }

    /**
     * Base URL checks that hold for every transport.
     *
     * @throws Page2PdfException ErrorType::Configuration
     */
    private function assertEndpoint(string $requestId): void
    {
        if ($this->baseUrl === '') {
            throw new Page2PdfException('page2pdf base URL is not configured.', requestId: $requestId, type: ErrorType::Configuration);
        }

        $host = strtolower((string) parse_url($this->baseUrl, PHP_URL_HOST));
        if (parse_url($this->baseUrl, PHP_URL_SCHEME) !== 'https' && ! self::isLoopbackHost($host)) {
            // The API key would travel in clear text.
            throw new Page2PdfException('page2pdf base URL must use https.', requestId: $requestId, type: ErrorType::Configuration);
        }
    }

    /** page2pdf's X-Request-Id if it is a safe one, else the one sent. */
    private static function responseId(array $headers, string $requestId): string
    {
        $id = $headers['x-request-id'] ?? null;

        return is_string($id) && preg_match(self::REQUEST_ID_PATTERN, $id) === 1 ? $id : $requestId;
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string, requestId: string} $response
     */
    private static function failure(array $response, string $summary, ?ErrorType $type = null): Page2PdfException
    {
        $status      = $response['status'];
        $problem     = str_contains($response['headers']['content-type'] ?? '', 'json') ? self::decodeJson($response['body']) : null;
        $problem     = is_array($problem) ? $problem : [];
        $problemType = self::text($problem['type'] ?? null, 200);
        $title       = self::text($problem['title'] ?? null, 200);
        $detail      = self::text($problem['detail'] ?? null, 1000);

        $type ??= ErrorType::fromProblemUrn($problemType) ?? ErrorType::fromStatus($status);

        $message = $summary . ' (HTTP ' . $status . ')';
        if (($detail ?? $title) !== null) {
            $message .= ': ' . ($detail ?? $title);
        }

        $retryAfter = $response['headers']['retry-after'] ?? null;

        return new Page2PdfException(
            $message,
            $status,
            null,
            $status,
            $response['requestId'],
            $retryAfter !== null && ctype_digit($retryAfter) ? (int) $retryAfter : null,
            $type,
            $problemType,
            $title,
            $detail,
        );
    }

    /** A single-line string of at most $max characters, or null. */
    private static function text(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value));

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    /** The Content-Disposition filename (filename* first) if it is a safe PDF name, else null. */
    private static function filenameFrom(?string $disposition): ?string
    {
        if ($disposition === null) {
            return null;
        }

        $name = null;
        if (preg_match("/filename\\*\\s*=\\s*UTF-8''([^;\\s]+)/i", $disposition, $m) === 1) {
            $name = rawurldecode($m[1]);
        } elseif (preg_match('/filename\s*=\s*"([^"]*)"/i', $disposition, $m) === 1 || preg_match('/filename\s*=\s*([^;\s]+)/i', $disposition, $m) === 1) {
            $name = $m[1];
        }

        return $name !== null && self::isSafeFilename($name) ? $name : null;
    }

    /** As page2pdf's own rule: 5-200 bytes of UTF-8, ends .pdf, no separators, quotes or control characters. */
    private static function isSafeFilename(string $name): bool
    {
        return strlen($name) >= 5
            && strlen($name) <= 200
            && mb_check_encoding($name, 'UTF-8')
            && preg_match('/[\x00-\x1F\x7F\/\\\\"]/', $name) === 0
            && str_ends_with(strtolower($name), '.pdf')
            && $name[0] !== '.';
    }

    /** @param mixed $sink */
    private static function assertWritableStream($sink): void
    {
        if (! is_resource($sink) || get_resource_type($sink) !== 'stream') {
            throw self::invalid('The sink must be an open stream resource.');
        }
        $mode = stream_get_meta_data($sink)['mode'] ?? '';
        if (strpbrk($mode, 'waxc+') === false) {
            throw self::invalid('The sink must be opened for writing.');
        }
    }

    /** @param resource $sink */
    private static function writeAll($sink, string $data): bool
    {
        while ($data !== '') {
            $written = @fwrite($sink, $data);
            if ($written === false || $written === 0) {
                return false;
            }
            $data = (string) substr($data, $written);
        }

        return true;
    }

    private static function invalid(string $message): Page2PdfException
    {
        return new Page2PdfException($message, type: ErrorType::InvalidArgument);
    }

    private static function decodeJson(string $body): mixed
    {
        try {
            return json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
    }

    private static function isLoopbackHost(string $host): bool
    {
        return $host === 'localhost' || str_ends_with($host, '.localhost') || $host === '127.0.0.1' || $host === '[::1]';
    }

    private function newRequestId(): string
    {
        return bin2hex(random_bytes(16));
    }
}
