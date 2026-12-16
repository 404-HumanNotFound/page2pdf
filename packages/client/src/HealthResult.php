<?php

declare(strict_types=1);

namespace Page2Pdf\Client;

/**
 * The answer to GET /v1/health. Never thrown: an unreachable or degraded page2pdf is
 * `up = false` with the reason in `error`.
 */
final class HealthResult
{
    public function __construct(
        public readonly bool $up,
        /** page2pdf's `status` ("ok", "degraded"), when it answered with one. */
        public readonly ?string $status = null,
        /** page2pdf's `renderer` ("up", "down"), when it answered with one. */
        public readonly ?string $renderer = null,
        /** HTTP status; null when no response was received. */
        public readonly ?int $httpStatus = null,
        public readonly ?string $requestId = null,
        /** Why it isn't up; null when it is. */
        public readonly ?Page2PdfException $error = null,
        public readonly int $durationMs = 0,
    ) {
    }

    public function isUp(): bool
    {
        return $this->up;
    }

    /** @return array{up: bool, status: ?string, renderer: ?string, httpStatus: ?int, requestId: ?string, error: ?string, errorType: ?string, durationMs: int} */
    public function toArray(): array
    {
        return [
            'up'         => $this->up,
            'status'     => $this->status,
            'renderer'   => $this->renderer,
            'httpStatus' => $this->httpStatus,
            'requestId'  => $this->requestId,
            'error'      => $this->error?->getMessage(),
            'errorType'  => $this->error?->type?->value,
            'durationMs' => $this->durationMs,
        ];
    }
}
