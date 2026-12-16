<?php

declare(strict_types=1);

namespace Page2Pdf\Renderer;

use CurlHandle;
use Gotenberg\Gotenberg;
use Gotenberg\Modules\ChromiumCookie;
use Gotenberg\Modules\ChromiumPdf;
use Gotenberg\PaperSize;
use Gotenberg\SameSite;
use Gotenberg\Stream;
use Page2Pdf\Renderer\Exception\InvalidOptionsException;
use Page2Pdf\Renderer\Exception\RendererUnavailableException;
use Page2Pdf\Renderer\Exception\RenderFailedException;
use Page2Pdf\Renderer\Exception\RenderTimeoutException;
use Page2Pdf\Renderer\Exception\UrlNotAllowedException;
use Psr\Http\Message\RequestInterface;

/**
 * Renders HTML or an allowed URL to PDF through Gotenberg 9 and streams the
 * result to a callback without holding the whole PDF in memory or on disk.
 *
 * Supported Gotenberg major version: 9.
 *
 * Content is passed to the official client as strings. The client keeps each
 * one in a php://temp stream, which moves to a temporary file above 2 MB: hosts
 * that must keep documents off disk need sys_temp_dir on memory-backed storage.
 */
final class Renderer
{
    public const GOTENBERG_MAJOR = 9;
    public const MAX_ASSETS      = 100;
    /** Asset name rule; published as 'alnum._-' (first character 'alnum'), at most ASSET_NAME_MAX. */
    public const ASSET_NAME_MAX  = 128;
    public const RESERVED_NAMES  = ['index.html', 'header.html', 'footer.html'];
    private const ERROR_BODY_CAP = 4096;

    public function __construct(private readonly RendererConfig $config)
    {
    }

    /**
     * Renders an HTML document.
     *
     * @param array<string, string>                                  $assets   file name → raw bytes, referenced from the HTML by name
     * @param callable(int $status, ?int $contentLength): void        $onStart  called once, before the first chunk, only on success
     * @param callable(string $chunk): bool                          $onChunk  return false to stop (e.g. the caller disconnected)
     *
     * @throws UrlNotAllowedException|InvalidOptionsException|RenderFailedException|RenderTimeoutException|RendererUnavailableException
     */
    public function streamHtml(
        string $html,
        array $assets,
        RenderOptions $options,
        callable $onStart,
        callable $onChunk,
        ?string $traceId = null,
    ): StreamResult {
        if ($html === '') {
            throw new InvalidOptionsException('The HTML document is empty.');
        }
        if (count($assets) > self::MAX_ASSETS) {
            throw new InvalidOptionsException('At most ' . self::MAX_ASSETS . ' assets are allowed.');
        }

        $builder = $this->builder($options, $traceId);
        $streams = [];
        foreach ($assets as $name => $bytes) {
            $name = (string) $name;
            if (! self::isAssetName($name)) {
                throw new InvalidOptionsException('Asset names must be 1 to 128 letters, digits, dots, dashes or underscores, start with a letter or digit, and not be index.html, header.html or footer.html.');
            }
            if (! is_string($bytes)) {
                throw new InvalidOptionsException('Asset contents must be strings.');
            }
            $streams[] = Stream::string($name, $bytes);
        }
        if ($streams !== []) {
            $builder->assets(...$streams);
        }

        return $this->send($builder->html(Stream::string('index.html', $html)), $onStart, $onChunk);
    }

    /**
     * Renders a URL. Refused unless the policy allows it; the policy's
     * normalised URL is what is sent.
     *
     * The final page must stay on the target URL's origin. Gotenberg blocks a
     * redirect to a host off its allow-list, but then prints Chromium's error
     * page as a normal PDF. So every URL render carries a waitForExpression
     * pinning window.location.origin, and anything else fails as
     * RenderFailedException. Same-origin redirects are fine. A failure waits
     * out Gotenberg's --api-timeout before it's reported, and Gotenberg doesn't
     * always say which wait gave up. So a URL render that times out reports both
     * possible causes, and never returns the error page.
     *
     * Credentials, when given, go only to the target URL's origin: each header
     * carries a Gotenberg scope built here from the normalised URL, and cookies
     * are host-only, Secure, HttpOnly and SameSite=Lax. Other hosts the page
     * loads from, and redirect targets, never receive them.
     *
     * @param callable(int $status, ?int $contentLength): void $onStart
     * @param callable(string $chunk): bool                    $onChunk
     *
     * @throws UrlNotAllowedException|InvalidOptionsException|RenderFailedException|RenderTimeoutException|RendererUnavailableException
     */
    public function streamUrl(
        string $url,
        UrlPolicy $policy,
        RenderOptions $options,
        callable $onStart,
        callable $onChunk,
        ?string $traceId = null,
        #[\SensitiveParameter] ?Credentials $credentials = null,
    ): StreamResult {
        foreach (['header' => $options->headerHtml, 'footer' => $options->footerHtml] as $which => $template) {
            if ($template !== null && self::usesUrlPlaceholder($template)) {
                throw new InvalidOptionsException("The $which template uses the url placeholder, which is refused for URL renders because it could print a token into the PDF.");
            }
        }

        $normalised = $policy->check($url);
        $builder    = $this->builder($options, $traceId);
        $builder->waitForExpression(self::originExpression($normalised));

        if ($credentials !== null && ! $credentials->isEmpty()) {
            $host = (string) parse_url($normalised, PHP_URL_HOST);
            if ($credentials->headers() !== []) {
                $scope   = self::originScope($host);
                $headers = [];
                foreach ($credentials->headers() as $name => $value) {
                    $headers[$name] = $value . ';scope=' . $scope;
                }
                $builder->extraHttpHeaders($headers);
            }
            if ($credentials->cookies() !== []) {
                $builder->cookies(...array_map(
                    static fn (array $c): ChromiumCookie => new ChromiumCookie($c['name'], $c['value'], $host, $c['path'], true, true, SameSite::Lax),
                    $credentials->cookies(),
                ));
            }
        } else {
            $credentials = null;
        }

        return $this->send($builder->url($normalised), $onStart, $onChunk, $credentials, true);
    }

    /**
     * Checks that Gotenberg answers its health route.
     *
     * @return array{up: bool, status: int|null, detail: string|null}
     */
    public function health(int $timeout = 5): array
    {
        $ch = curl_init($this->config->baseUrl() . '/health');
        curl_setopt_array($ch, $this->commonCurlOptions() + [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => min($timeout, $this->config->connectTimeout),
        ]);
        $body   = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error  = curl_errno($ch) !== 0 ? curl_error($ch) : null;
        curl_close($ch);

        if ($body === false || $status === 0) {
            return ['up' => false, 'status' => null, 'detail' => $error ?? 'no response'];
        }
        $decoded = json_decode((string) $body, true);
        $up      = $status === 200 && is_array($decoded) && ($decoded['status'] ?? null) === 'up';

        return ['up' => $up, 'status' => $status, 'detail' => $up ? null : 'renderer reported status ' . $status];
    }

    /**
     * True if a header or footer template uses Chromium's url placeholder
     * (an element with class "url"). Errs on the side of refusing.
     */
    public static function usesUrlPlaceholder(string $template): bool
    {
        return preg_match('/class\s*=\s*(?:"[^"]*\burl\b[^"]*"|\'[^\']*\burl\b[^\']*\'|url\b)/i', $template) === 1;
    }

    /**
     * JavaScript that is true only once the page is on the normalised URL's
     * origin (https, port 443, which UrlPolicy guarantees).
     */
    public static function originExpression(string $normalisedUrl): string
    {
        $origin = 'https://' . (string) parse_url($normalisedUrl, PHP_URL_HOST);

        return 'window.location.origin === ' . json_encode($origin, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * Gotenberg scope (a Go RE2 pattern matched against each request URL) for
     * the https origin of $host on port 443, the only form UrlPolicy allows.
     * Every non-alphanumeric character is escaped, which RE2 accepts.
     */
    public static function originScope(string $host): string
    {
        $escaped = preg_replace('/[^A-Za-z0-9]/', '\\\\$0', $host) ?? '';

        return '^https://' . $escaped . '(?::443)?(?:[/?#]|$)';
    }

    public static function isAssetName(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,' . (self::ASSET_NAME_MAX - 1) . '}$/D', $name) === 1
            && ! in_array(strtolower($name), self::RESERVED_NAMES, true);
    }

    private function builder(RenderOptions $options, ?string $traceId): ChromiumPdf
    {
        $b = Gotenberg::chromium($this->config->baseUrl())->pdf();
        $b->paperSize(PaperSize::from($options->paper));
        $b->margins($options->margins['top'], $options->margins['bottom'], $options->margins['left'], $options->margins['right']);
        if ($options->isLandscape()) {
            $b->landscape();
        }
        if ($options->printBackground) {
            $b->printBackground();
        }
        if ($options->headerHtml !== null) {
            $b->header(Stream::string('header.html', $options->headerHtml));
        }
        if ($options->footerHtml !== null) {
            $b->footer(Stream::string('footer.html', $options->footerHtml));
        }

        if ($options->waitFor === RenderOptions::WAIT_IDLE) {
            $b->skipNetworkIdleEvent(false);
        } else {
            $b->skipNetworkIdleEvent(true);
            if ($options->waitsForSelector()) {
                $b->waitForSelector($options->waitFor);
            }
        }

        // Fail on an error status for the main page (Gotenberg's default range, made explicit).
        $b->failOnHttpStatusCodes(499, 599);

        if ($traceId !== null && preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $traceId) === 1) {
            $b->correlationId($traceId);
        }

        return $b;
    }

    /**
     * Sends the request with cURL and relays the body chunk by chunk.
     *
     * @param callable(int, ?int): void $onStart
     * @param callable(string): bool    $onChunk
     */
    private function send(RequestInterface $request, callable $onStart, callable $onChunk, #[\SensitiveParameter] ?Credentials $credentials = null, bool $urlRender = false): StreamResult
    {
        // Gotenberg's error bodies can echo form fields, credentials included,
        // and curl messages can carry anything: scrub before anything is reported.
        $clean = static fn (string $m): string => self::redact($credentials?->scrub($m) ?? $m);

        $body = $request->getBody();
        $body->rewind();
        $size = $body->getSize();

        $headers = ['Expect:'];
        foreach ($request->getHeaders() as $name => $values) {
            $headers[] = $name . ': ' . implode(', ', $values);
        }

        $status        = 0;
        $contentLength = null;
        $started       = false;
        $aborted       = false;
        $bytes         = 0;
        $errorBody     = '';

        $ch = curl_init((string) $request->getUri());
        curl_setopt_array($ch, $this->commonCurlOptions() + [
            CURLOPT_UPLOAD         => true,
            CURLOPT_CUSTOMREQUEST  => 'POST',
            CURLOPT_INFILESIZE     => $size ?? -1,
            CURLOPT_READFUNCTION   => static fn (CurlHandle $h, $fd, int $len): string => $body->eof() ? '' : $body->read($len),
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_CONNECTTIMEOUT => $this->config->connectTimeout,
            // The whole exchange: the render itself plus relaying the PDF to a possibly slow caller.
            CURLOPT_TIMEOUT        => $this->config->renderTimeout + 5 + $this->config->transferTimeout,
            CURLOPT_HEADERFUNCTION => static function (CurlHandle $h, string $line) use (&$status, &$contentLength): int {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                    $status        = (int) $m[1];
                    $contentLength = null;
                } elseif (stripos($line, 'content-length:') === 0) {
                    $value         = trim(substr($line, 15));
                    $contentLength = ctype_digit($value) ? (int) $value : null;
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION  => static function (CurlHandle $h, string $chunk) use (&$status, &$contentLength, &$started, &$aborted, &$bytes, &$errorBody, $onStart, $onChunk): int {
                if ($status !== 200) {
                    if (strlen($errorBody) < self::ERROR_BODY_CAP) {
                        $errorBody .= substr($chunk, 0, self::ERROR_BODY_CAP - strlen($errorBody));
                    }

                    return strlen($chunk);
                }
                if (! $started) {
                    $started = true;
                    $onStart($status, $contentLength);
                }
                if ($onChunk($chunk) === false) {
                    $aborted = true;

                    return 0; // makes cURL abort the transfer
                }
                $bytes += strlen($chunk);

                return strlen($chunk);
            },
        ]);

        $before   = microtime(true);
        curl_exec($ch);
        $errno    = curl_errno($ch);
        $curlErr  = curl_error($ch);
        $elapsed  = microtime(true) - $before;
        curl_close($ch);

        if ($started || ($status === 200 && $errno === 0)) {
            if (! $started) {
                $onStart($status, $contentLength); // empty 200 body
            }
            if ($aborted) {
                return new StreamResult($bytes, $contentLength, StreamResult::CLIENT_ABORTED, 'the caller stopped reading');
            }
            if ($contentLength !== null && $bytes !== $contentLength && ($errno === 0 || $errno === CURLE_PARTIAL_FILE)) {
                return new StreamResult($bytes, $contentLength, StreamResult::LENGTH_MISMATCH, "received $bytes of $contentLength bytes");
            }
            if ($errno !== 0) {
                return new StreamResult($bytes, $contentLength, StreamResult::UPSTREAM_FAILED, $clean($curlErr));
            }
            if ($contentLength !== null && $bytes !== $contentLength) {
                return new StreamResult($bytes, $contentLength, StreamResult::LENGTH_MISMATCH, "received $bytes of $contentLength bytes");
            }

            return new StreamResult($bytes, $contentLength, StreamResult::COMPLETE);
        }

        $timedOut = sprintf('The render did not finish within %d seconds.', $this->config->renderTimeout)
            . ($urlRender ? ' The page may have redirected to another host (often a login page) or failed to load: URL renders must stay on the requested origin.' : '');
        if ($errno === CURLE_OPERATION_TIMEDOUT) {
            throw new RenderTimeoutException($timedOut);
        }
        if ($errno !== 0 && $status === 0) {
            throw new RendererUnavailableException('The renderer could not be reached: ' . $clean($curlErr));
        }

        // With credentials, Gotenberg's body is never reported: it can quote them.
        $detail = $credentials === null ? $clean(trim(preg_replace('/\s+/', ' ', $errorBody) ?? '')) : '';
        // Gotenberg answers 503 when its own --api-timeout expires (including a
        // waitForSelector that never matched).
        // The origin pin never became true: the page went elsewhere (a redirect
        // to another origin, usually a login page) or failed to load.
        if (str_contains($errorBody, '(waitForExpression) did not become true')) {
            throw new RenderFailedException('The page did not stay on the requested origin: it redirected to another host (often a login page) or failed to load.');
        }
        if ($status === 503 && ($elapsed >= $this->config->renderTimeout - 1 || preg_match('/time limit|timed? ?out|deadline/i', $errorBody) === 1)) {
            throw new RenderTimeoutException($timedOut);
        }

        throw match (true) {
            in_array($status, [400, 409, 413, 422], true) => new RenderFailedException('The page failed to load or render' . ($detail !== '' ? ': ' . $detail : '.')),
            $status === 401                               => new RendererUnavailableException('The renderer refused the request; check its basic auth settings.'),
            // Gotenberg's answer when its allow/deny lists or private-IP rules refuse the URL.
            $status === 403                               => new UrlNotAllowedException('The renderer refused to load the URL (its allow/deny lists or private-address rules).'),
            default                                       => new RendererUnavailableException("The renderer answered with status $status."),
        };
    }

    /** @return array<int, mixed> */
    private function commonCurlOptions(): array
    {
        $options = [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_NOSIGNAL       => true,
        ];
        if ($this->config->basicAuthUser !== null) {
            $options[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;
            $options[CURLOPT_USERPWD]  = $this->config->basicAuthUser . ':' . $this->config->basicAuthPassword;
        }

        return $options;
    }

    /**
     * Removes query strings and fragments from any URL in a message, so tokens
     * never reach error responses or logs.
     */
    public static function redact(string $message): string
    {
        $message = preg_replace('~((?:https?|wss?|ftp|file)://[^\s?#"\'<>]*)[?#][^\s"\'<>]*~i', '$1?[redacted]', $message) ?? '';

        return substr($message, 0, 500);
    }
}
