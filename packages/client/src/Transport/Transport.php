<?php

declare(strict_types=1);

namespace Page2Pdf\Client\Transport;

/**
 * Sends one HTTP request for Page2PdfClient. The client keeps every page2pdf rule (https,
 * request IDs, error bodies, the PDF check, sinks, retries); a transport only moves bytes.
 *
 * Built in: CurlTransport (the default; ext-curl) and Psr18Transport (any PSR-18 client).
 *
 * A transport must:
 *   - send $request as given, without following redirects;
 *   - call $onResponse once with the final status and the response headers (names lower-cased,
 *     one value each) before the first body chunk, even when the body is empty;
 *   - pass the body to $onChunk as it arrives; when $onChunk returns false, stop reading and
 *     return normally (the client knows why it stopped);
 *   - throw TransportException for anything else that stops the exchange (no connection, TLS,
 *     timeout, a body cut short), never put header values or the body in its message.
 */
interface Transport
{
    /**
     * @param callable(int, array<string, string>): void $onResponse
     * @param callable(string): bool                     $onChunk
     *
     * @throws TransportException
     */
    public function send(Request $request, callable $onResponse, callable $onChunk): Response;
}
