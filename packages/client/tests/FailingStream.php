<?php

declare(strict_types=1);

namespace Page2Pdf\Client\Tests;

/** A stream wrapper that accepts nothing, for the sink-write failure. */
final class FailingStream
{
    /** @var resource|null */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        return 0;
    }

    public function stream_eof(): bool
    {
        return true;
    }
}
