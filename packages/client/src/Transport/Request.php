<?php

declare(strict_types=1);

namespace Page2Pdf\Client\Transport;

/**
 * An HTTP request Page2PdfClient asks a Transport to send. Headers include the API key: a
 * transport must never log them or put them in an exception.
 */
final class Request
{
    /**
     * @param array<string, string> $headers name => value
     * @param int                   $timeout        seconds for the whole exchange
     * @param int                   $connectTimeout seconds to establish the connection
     */
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        #[\SensitiveParameter] public readonly array $headers,
        #[\SensitiveParameter] public readonly ?string $body,
        public readonly int $timeout,
        public readonly int $connectTimeout,
    ) {
    }

    /** The URL's host, lower-cased ('' if none). */
    public function host(): string
    {
        return strtolower((string) parse_url($this->url, PHP_URL_HOST));
    }

    public function __debugInfo(): array
    {
        return [
            'method'         => $this->method,
            'url'            => $this->url,
            'headers'        => array_keys($this->headers),
            'body'           => $this->body === null ? null : strlen($this->body) . ' bytes',
            'timeout'        => $this->timeout,
            'connectTimeout' => $this->connectTimeout,
        ];
    }
}
