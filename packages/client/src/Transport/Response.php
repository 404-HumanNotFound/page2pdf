<?php

declare(strict_types=1);

namespace Page2Pdf\Client\Transport;

/**
 * What a Transport received. The body went to the $onChunk callback, so it isn't here.
 */
final class Response
{
    /**
     * @param array<string, string> $headers lower-cased name => value
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly int $durationMs,
    ) {
    }
}
