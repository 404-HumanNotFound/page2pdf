<?php

declare(strict_types=1);

namespace Page2Pdf\Client\Transport;

use Page2Pdf\Client\ErrorType;

/**
 * The default Transport: ext-curl, with the body streamed to the client as it arrives.
 *
 * TLS: verifyTls = null (the default) verifies certificates, except for loopback hosts (`localhost`,
 * `*.localhost`, 127.0.0.1, [::1]) when no CA bundle is given (usually a self-signed development
 * certificate). With caBundle set (a PEM file, e.g. a development CA), null verifies for every
 * host. caBundle replaces cURL's CA file (CURLOPT_CAINFO); a libcurl built with a CA directory
 * (Debian: /etc/ssl/certs) still trusts that too, so it adds trust rather than narrowing it.
 * Pass true or false to force verification.
 */
final class CurlTransport implements Transport
{
    /**
     * @param bool|null   $verifyTls null = verify, except (*.)localhost when there's no CA bundle
     * @param string|null $caBundle  PEM file of CAs to trust (CURLOPT_CAINFO)
     */
    public function __construct(
        private readonly ?bool $verifyTls = null,
        private readonly ?string $caBundle = null,
    ) {
    }

    public function send(Request $request, callable $onResponse, callable $onChunk): Response
    {
        if (! extension_loaded('curl')) {
            throw new TransportException('ext-curl is not loaded: install it, or give Page2PdfClient another Transport (e.g. Psr18Transport).', ErrorType::Configuration);
        }

        $caBundle = $this->caBundle !== null && trim($this->caBundle) !== '' ? $this->caBundle : null;
        if ($caBundle !== null && (! is_file($caBundle) || ! is_readable($caBundle))) {
            throw new TransportException('page2pdf CA bundle is not a readable file: ' . $caBundle, ErrorType::Configuration);
        }
        $verify = $this->verifyTls ?? ($caBundle !== null || ! self::isLoopbackHost($request->host()));

        $status   = 0;
        $headers  = [];
        $notified = false;
        $aborted  = false;

        $notify = static function () use (&$status, &$headers, &$notified, $onResponse): void {
            if (! $notified) {
                $notified = true;
                $onResponse($status, $headers);
            }
        };

        $lines = ['Expect:'];
        foreach ($request->headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        $options = [
            CURLOPT_CUSTOMREQUEST  => $request->method,
            CURLOPT_HTTPHEADER     => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_CONNECTTIMEOUT => max(1, $request->connectTimeout),
            CURLOPT_TIMEOUT        => max(1, $request->timeout),
            CURLOPT_SSL_VERIFYPEER => $verify,
            CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$status, &$headers): int {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                    $status  = (int) $m[1]; // a new response (e.g. after 100 Continue)
                    $headers = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $headers[strtolower(trim($name))] = trim($value);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($ch, string $data) use ($notify, $onChunk, &$aborted): int {
                $notify();
                if ($onChunk($data) === false) {
                    $aborted = true;

                    return 0;
                }

                return strlen($data);
            },
        ];
        if ($request->body !== null) {
            $options[CURLOPT_POSTFIELDS] = $request->body;
        }
        if ($caBundle !== null) {
            $options[CURLOPT_CAINFO] = $caBundle;
        }

        $started = hrtime(true);
        $ch      = curl_init($request->url);
        if ($ch === false) {
            throw new TransportException('cURL could not be initialised.', ErrorType::Configuration);
        }
        curl_setopt_array($ch, $options);
        $result     = curl_exec($ch);
        $errno      = curl_errno($ch);
        $error      = curl_error($ch);
        $durationMs = intdiv(hrtime(true) - $started, 1_000_000);

        if (! $aborted && ($result === false || $errno !== 0)) {
            [$type, $message] = match (true) {
                $errno === CURLE_PARTIAL_FILE             => [ErrorType::Truncated, "page2pdf response was cut short: {$error}"],
                $errno === CURLE_OPERATION_TIMEDOUT       => [ErrorType::Timeout, "page2pdf did not answer within the client's timeout: {$error}"],
                in_array($errno, self::tlsErrors(), true) => [ErrorType::Tls, "TLS with page2pdf failed: {$error} (trust its CA with caBundle; set verifyTls to false only for a development host)"],
                $status === 0                             => [ErrorType::ConnectionFailed, "Could not reach page2pdf: {$error}"],
                default                                   => [ErrorType::ConnectionFailed, "page2pdf connection failed: {$error}"],
            };
            if ($status !== 0) {
                $notify(); // the client records the status and the response's request ID
            }

            throw new TransportException($message, $type);
        }
        $notify();

        return new Response($status, $headers, $durationMs);
    }

    private static function isLoopbackHost(string $host): bool
    {
        return $host === 'localhost' || str_ends_with($host, '.localhost') || $host === '127.0.0.1' || $host === '[::1]';
    }

    /** @return list<int> */
    private static function tlsErrors(): array
    {
        $codes = [];
        foreach (['CURLE_SSL_CONNECT_ERROR', 'CURLE_SSL_CERTPROBLEM', 'CURLE_SSL_CIPHER', 'CURLE_SSL_CACERT', 'CURLE_SSL_CACERT_BADFILE',
            'CURLE_SSL_PEER_CERTIFICATE', 'CURLE_PEER_FAILED_VERIFICATION', 'CURLE_SSL_ISSUER_ERROR', 'CURLE_SSL_CRL_BADFILE'] as $name) {
            if (defined($name)) {
                $codes[] = constant($name);
            }
        }

        return $codes;
    }
}
