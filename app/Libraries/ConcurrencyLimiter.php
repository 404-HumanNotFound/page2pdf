<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * A host-wide limit on renders in flight, shared by all PHP-FPM workers.
 *
 * Each slot is an flock() on an empty file. The lock is released by release(),
 * on destruction, or by the OS if the worker dies, so slots cannot leak.
 */
final class ConcurrencyLimiter
{
    /** @var resource|null */
    private $handle = null;

    public function __construct(
        private readonly string $dir,
        private readonly int $slots,
        private readonly int $waitSeconds,
    ) {
    }

    public function acquire(): bool
    {
        if ($this->handle !== null) {
            return true;
        }
        if (! is_dir($this->dir) && ! @mkdir($this->dir, 0700, true) && ! is_dir($this->dir)) {
            throw new \RuntimeException('Cannot create the lock directory.');
        }

        $deadline = microtime(true) + max(0, $this->waitSeconds);
        do {
            $offset = random_int(0, max(0, $this->slots - 1));
            for ($i = 0; $i < $this->slots; $i++) {
                $slot = ($offset + $i) % $this->slots;
                $fh   = @fopen($this->dir . DIRECTORY_SEPARATOR . "render-slot-$slot.lock", 'c');
                if ($fh === false) {
                    throw new \RuntimeException('Cannot open a lock file.');
                }
                if (flock($fh, LOCK_EX | LOCK_NB)) {
                    $this->handle = $fh;

                    return true;
                }
                fclose($fh);
            }
            usleep(100_000);
        } while (microtime(true) < $deadline);

        return false;
    }

    public function release(): void
    {
        if ($this->handle !== null) {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
            $this->handle = null;
        }
    }

    public function __destruct()
    {
        $this->release();
    }
}
