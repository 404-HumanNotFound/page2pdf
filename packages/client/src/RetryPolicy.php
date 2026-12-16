<?php

declare(strict_types=1);

namespace Page2Pdf\Client;

use Closure;

/**
 * When the client tries a failed render again. Renders are stateless on page2pdf, so a retry
 * has no side effect there; the cost is the caller's wait. No retry is made once any byte has
 * been written to a sink.
 *
 * The wait is page2pdf's Retry-After when it sent one, else baseDelay doubled per retry with
 * up to 25% jitter. A wait over maxDelay (Retry-After included) is not made: the failure is
 * thrown at once, since the caller is usually a person waiting on a page.
 */
final class RetryPolicy
{
    /** @var list<ErrorType> */
    public readonly array $retryOn;

    private readonly ?Closure $sleep;
    private readonly ?Closure $onRetry;

    /**
     * @param int                  $maxRetries retries after the first attempt (0 = none)
     * @param float                $baseDelay  seconds before the first retry without Retry-After
     * @param float                $maxDelay   longest wait the policy will make, in seconds
     * @param list<ErrorType>|null $retryOn    types to retry; null = ErrorType::transient()
     * @param callable(float): void|null                         $sleep   waits; default usleep (tests pass a recorder)
     * @param callable(Page2PdfException, int, float): void|null $onRetry called before each wait with the
     *                                                                     failure, the attempt that failed and the delay
     */
    public function __construct(
        public readonly int $maxRetries = 0,
        public readonly float $baseDelay = 1.0,
        public readonly float $maxDelay = 10.0,
        ?array $retryOn = null,
        ?callable $sleep = null,
        ?callable $onRetry = null,
    ) {
        $this->retryOn = array_values($retryOn ?? ErrorType::transient());
        $this->sleep   = $sleep === null ? null : $sleep(...);
        $this->onRetry = $onRetry === null ? null : $onRetry(...);
    }

    public static function none(): self
    {
        return new self(0);
    }

    /**
     * The seconds to wait before retrying after $e on attempt $attempt (1-based), or null
     * not to retry.
     */
    public function delayFor(Page2PdfException $e, int $attempt): ?float
    {
        if ($attempt > $this->maxRetries || $e->type === null || ! in_array($e->type, $this->retryOn, true)) {
            return null;
        }

        $delay = $e->retryAfter !== null
            ? (float) $e->retryAfter
            : $this->baseDelay * (2 ** ($attempt - 1)) * (1 + mt_rand(0, 250) / 1000);

        return $delay <= $this->maxDelay ? max(0.0, $delay) : null;
    }

    public function wait(float $seconds): void
    {
        if ($this->sleep !== null) {
            ($this->sleep)($seconds);

            return;
        }
        usleep((int) round($seconds * 1_000_000));
    }

    public function notify(Page2PdfException $e, int $attempt, float $delay): void
    {
        if ($this->onRetry !== null) {
            ($this->onRetry)($e, $attempt, $delay);
        }
    }
}
