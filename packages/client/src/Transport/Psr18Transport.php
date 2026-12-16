<?php

declare(strict_types=1);

namespace Page2Pdf\Client\Transport;

use Page2Pdf\Client\ErrorType;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Throwable;

/**
 * A Transport over any PSR-18 HTTP client (needs psr/http-client and psr/http-factory; this is
 * the only class in the package that uses them, so the rest loads without them).
 *
 * The PSR-18 client's own configuration decides what Request::$timeout, $connectTimeout and the
 * TLS settings would: PSR-18 has no per-request options. Set them on the client, e.g. Guzzle:
 *
 *     new Psr18Transport(
 *         new \GuzzleHttp\Client(['timeout' => 60, 'connect_timeout' => 10, 'stream' => true]),
 *         $factory = new \GuzzleHttp\Psr7\HttpFactory(),
 *         $factory,
 *     );
 *
 * `stream => true` matters: without it the client holds the whole PDF in memory (or a temp
 * file) before the first byte reaches a sink. Its timeout should be at least
 * Page2PdfClient::renderTimeout(), or a busy page2pdf looks like a client failure.
 *
 * Failures: NetworkExceptionInterface is ConnectionFailed (Timeout or Tls when its message says
 * so); any other ClientExceptionInterface is ConnectionFailed; an error while reading the body
 * is Truncated. A body shorter than its Content-Length is caught by the client.
 */
final class Psr18Transport implements Transport
{
    private const CHUNK = 8192;

    public function __construct(
        private readonly ClientInterface $client,
        private readonly RequestFactoryInterface $requestFactory,
        private readonly StreamFactoryInterface $streamFactory,
    ) {
    }

    public function send(Request $request, callable $onResponse, callable $onChunk): Response
    {
        $psrRequest = $this->requestFactory->createRequest($request->method, $request->url);
        foreach ($request->headers as $name => $value) {
            $psrRequest = $psrRequest->withHeader($name, $value);
        }
        if ($request->body !== null) {
            $psrRequest = $psrRequest->withBody($this->streamFactory->createStream($request->body));
        }

        $started = hrtime(true);

        try {
            $response = $this->client->sendRequest($psrRequest);
        } catch (NetworkExceptionInterface $e) {
            throw self::networkFailure($e);
        } catch (ClientExceptionInterface $e) {
            throw new TransportException('page2pdf request failed: ' . self::reason($e), ErrorType::ConnectionFailed, $e);
        }

        $headers = [];
        foreach (array_keys($response->getHeaders()) as $name) {
            $headers[strtolower((string) $name)] = $response->getHeaderLine((string) $name);
        }
        $status = $response->getStatusCode();
        $onResponse($status, $headers);

        $body = $response->getBody();

        try {
            if ($body->isSeekable() && $body->tell() !== 0) {
                $body->rewind();
            }
            while (! $body->eof()) {
                $chunk = $body->read(self::CHUNK);
                if ($chunk === '') {
                    break; // nothing more (a short body is the client's Content-Length check)
                }
                if ($onChunk($chunk) === false) {
                    break;
                }
            }
        } catch (Throwable $e) {
            throw new TransportException('page2pdf response was cut short: ' . self::reason($e), ErrorType::Truncated, $e);
        } finally {
            $body->close();
        }

        return new Response($status, $headers, intdiv(hrtime(true) - $started, 1_000_000));
    }

    private static function networkFailure(NetworkExceptionInterface $e): TransportException
    {
        $reason = self::reason($e);

        return match (true) {
            preg_match('/timed? ?out|timeout/i', $reason) === 1             => new TransportException("page2pdf did not answer within the client's timeout: {$reason}", ErrorType::Timeout, $e),
            preg_match('/\b(ssl|tls|certificate)\b/i', $reason) === 1      => new TransportException("TLS with page2pdf failed: {$reason}", ErrorType::Tls, $e),
            default                                                         => new TransportException("Could not reach page2pdf: {$reason}", ErrorType::ConnectionFailed, $e),
        };
    }

    /** The exception's message, single line and short (it can quote the URL, never headers). */
    private static function reason(Throwable $e): string
    {
        $message = trim((string) preg_replace('/\s+/', ' ', $e->getMessage()));

        return mb_substr($message !== '' ? $message : get_class($e), 0, 300);
    }
}
