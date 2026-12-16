<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Libraries\Exceptions\ApiProblem;
use CodeIgniter\Throttle\ThrottlerInterface;

/**
 * Per-key render rate limit (renders per minute), using CodeIgniter's token
 * bucket throttler on the configured cache. Use a shared cache (Redis,
 * Memcached) when several hosts serve the same keys.
 */
final class RateLimiter
{
    public function __construct(private readonly ThrottlerInterface $throttler)
    {
    }

    /**
     * @param string $bucket throttle bucket ('rate' = renders); each bucket is counted separately
     * @param string $limit  the refusal's wording, with %d for the limit
     *
     * @throws ApiProblem 429 with Retry-After
     */
    public function hit(string $keyId, int $perMinute, string $bucket = 'rate', string $limit = 'render %d documents a minute'): void
    {
        if (! $this->throttler->check('p2p_' . $bucket . '_' . $keyId, $perMinute, MINUTE)) {
            $retry = max(1, $this->throttler->getTokenTime());

            throw new ApiProblem(429, 'Too Many Requests', 'This API key may ' . sprintf($limit, $perMinute) . '.', ['Retry-After' => (string) $retry]);
        }
    }
}
