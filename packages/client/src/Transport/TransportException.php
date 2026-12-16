<?php

declare(strict_types=1);

namespace Page2Pdf\Client\Transport;

use Page2Pdf\Client\ErrorType;
use RuntimeException;
use Throwable;

/**
 * A Transport could not complete the exchange. Page2PdfClient turns it into a
 * Page2PdfException of the same type, with the request ID added.
 *
 * Types a transport uses: Configuration (it can't be used as set up), ConnectionFailed, Tls,
 * Timeout, Truncated. The message must not contain header values or the body.
 */
final class TransportException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ErrorType $type = ErrorType::ConnectionFailed,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
