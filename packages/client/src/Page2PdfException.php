<?php

declare(strict_types=1);

namespace Page2Pdf\Client;

use RuntimeException;
use Throwable;

/**
 * A page2pdf call failed. `type` says why (see ErrorType); the message carries page2pdf's
 * problem detail when there is one, never the API key, a credential or the document.
 */
class Page2PdfException extends RuntimeException
{
    public function __construct(
        string $message,
        int $code = 0,
        ?Throwable $previous = null,
        /** HTTP status from page2pdf; null when no response was received. */
        public readonly ?int $status = null,
        /** X-Request-Id of the call, for matching page2pdf's log line. */
        public readonly ?string $requestId = null,
        /** Seconds to wait before retrying (429 / 503), when page2pdf said so. */
        public readonly ?int $retryAfter = null,
        /** Why it failed; null only for exceptions built without one (treated as a server error). */
        public readonly ?ErrorType $type = null,
        /** The problem+json `type` exactly as page2pdf sent it, when it sent one. */
        public readonly ?string $problemType = null,
        /** The problem+json `title`. */
        public readonly ?string $title = null,
        /** The problem+json `detail`. */
        public readonly ?string $detail = null,
        /** Requests made, retries included. */
        public readonly int $attempts = 1,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /** Worth retrying later: rate-limited, busy, renderer down or slow, or no connection made. */
    public function isTransient(): bool
    {
        return $this->type?->isTransient()
            ?? in_array($this->status, [429, 502, 503, 504], true);
    }

    /** The same failure, recording how many requests were made. */
    public function withAttempts(int $attempts): static
    {
        return new static(
            $this->getMessage(), $this->getCode(), $this->getPrevious(), $this->status, $this->requestId,
            $this->retryAfter, $this->type, $this->problemType, $this->title, $this->detail, $attempts,
        );
    }
}
