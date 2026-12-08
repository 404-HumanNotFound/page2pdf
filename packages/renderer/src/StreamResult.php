<?php

declare(strict_types=1);

namespace Page2Pdf\Renderer;

/**
 * What happened once a PDF response had started. The HTTP status can no longer
 * change at that point, so a failure part-way is reported here, not thrown.
 */
final readonly class StreamResult
{
    public const COMPLETE          = 'complete';
    public const CLIENT_ABORTED    = 'client_aborted';
    public const UPSTREAM_FAILED   = 'upstream_failed';
    public const LENGTH_MISMATCH   = 'length_mismatch';

    public function __construct(
        public int $bytes,
        public ?int $contentLength,
        public string $outcome,
        public ?string $error = null,
    ) {
    }

    public function isComplete(): bool
    {
        return $this->outcome === self::COMPLETE;
    }
}
