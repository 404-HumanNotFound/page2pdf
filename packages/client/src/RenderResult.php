<?php

declare(strict_types=1);

namespace Page2Pdf\Client;

/**
 * A successful render. In memory mode `pdf` holds the document; with a sink it is null and
 * the document is in the caller's stream.
 */
final class RenderResult
{
    public function __construct(
        /** page2pdf's X-Request-Id (validated), else the one sent: quote it when matching page2pdf's log. */
        public readonly string $requestId,
        /** The X-Request-Id the client sent. */
        public readonly string $sentRequestId,
        /** The filename from page2pdf's Content-Disposition (validated), or null if none or unsafe. */
        public readonly ?string $filename,
        /** Bytes received. */
        public readonly int $bytes,
        /** Content-Length page2pdf declared, if any. */
        public readonly ?int $contentLength,
        /** Wall time of the successful request, in milliseconds. */
        public readonly int $durationMs,
        /** Requests made, retries included. */
        public readonly int $attempts,
        /** The PDF; null when it was written to a sink. */
        public readonly ?string $pdf = null,
    ) {
    }

    public function isStreamed(): bool
    {
        return $this->pdf === null;
    }

    /**
     * @throws Page2PdfException when the PDF went to a sink
     */
    public function pdf(): string
    {
        if ($this->pdf === null) {
            throw new Page2PdfException('The PDF was written to the sink, not kept in memory.', type: ErrorType::InvalidArgument);
        }

        return $this->pdf;
    }

    /** True if page2pdf answered to the request ID the client sent (it replaces unsafe ones). */
    public function requestIdMatches(): bool
    {
        return $this->requestId === $this->sentRequestId;
    }
}
