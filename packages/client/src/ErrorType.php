<?php

declare(strict_types=1);

namespace Page2Pdf\Client;

/**
 * Why a page2pdf call failed. The first group mirrors page2pdf's problem types
 * (`urn:page2pdf:problem:<value>`); the second covers failures found by the client itself.
 */
enum ErrorType: string
{
    // Reported by page2pdf (problem+json), or inferred from the HTTP status.
    case InvalidRequest   = 'invalid-request';    // 400
    case Unauthorized     = 'unauthorized';       // 401
    case TargetNotAllowed = 'target-not-allowed'; // 403
    case NotFound         = 'not-found';          // 404
    case RequestTooLarge  = 'request-too-large';  // 413
    case RenderFailed     = 'render-failed';      // 422
    case RateLimited      = 'rate-limited';       // 429
    case ServerError      = 'server-error';       // 500
    case RendererError    = 'renderer-error';     // 502
    case Unavailable      = 'unavailable';        // 503
    case RenderTimeout    = 'render-timeout';     // 504

    // Found by the client.
    case Configuration      = 'configuration';       // base URL, key, CA bundle
    case InvalidArgument    = 'invalid-argument';    // bad input, refused before sending
    case ConnectionFailed   = 'connection-failed';   // no connection made (refused, DNS)
    case Tls                = 'tls';                 // certificate or handshake failure
    case Timeout            = 'timeout';             // the client's own timeout ran out
    case Truncated          = 'truncated';           // fewer bytes than Content-Length
    case NotPdf             = 'not-pdf';             // 200, but the body isn't a PDF
    case SinkWriteFailed    = 'sink-write-failed';   // the caller's stream refused a write
    case UnexpectedResponse = 'unexpected-response'; // a status page2pdf never sends (e.g. 204, 3xx)

    private const URN_PREFIX = 'urn:page2pdf:problem:';

    /** The type a problem+json `type` names, or null if it isn't one of page2pdf's. */
    public static function fromProblemUrn(?string $urn): ?self
    {
        if ($urn === null || ! str_starts_with($urn, self::URN_PREFIX)) {
            return null;
        }
        $type = self::tryFrom(substr($urn, strlen(self::URN_PREFIX)));

        return $type !== null && $type->isServerType() ? $type : null;
    }

    /** The type for an error status when the body doesn't say (e.g. an nginx error page). */
    public static function fromStatus(int $status): self
    {
        return match (true) {
            $status === 400 => self::InvalidRequest,
            $status === 401 => self::Unauthorized,
            $status === 403 => self::TargetNotAllowed,
            $status === 404 => self::NotFound,
            $status === 413 => self::RequestTooLarge,
            $status === 422 => self::RenderFailed,
            $status === 429 => self::RateLimited,
            $status === 502 => self::RendererError,
            $status === 503 => self::Unavailable,
            $status === 504 => self::RenderTimeout,
            $status >= 500 && $status <= 599 => self::ServerError,
            $status >= 400 && $status <= 499 => self::InvalidRequest,
            default => self::UnexpectedResponse,
        };
    }

    /** Types worth trying again: rate limit, busy, renderer down or slow, no connection. */
    public static function transient(): array
    {
        return [self::RateLimited, self::RendererError, self::Unavailable, self::RenderTimeout, self::ConnectionFailed];
    }

    public function isTransient(): bool
    {
        return in_array($this, self::transient(), true);
    }

    /** True for the types page2pdf itself reports. */
    public function isServerType(): bool
    {
        return match ($this) {
            self::InvalidRequest, self::Unauthorized, self::TargetNotAllowed, self::NotFound,
            self::RequestTooLarge, self::RenderFailed, self::RateLimited, self::ServerError,
            self::RendererError, self::Unavailable, self::RenderTimeout => true,
            default => false,
        };
    }
}
