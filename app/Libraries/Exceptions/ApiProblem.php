<?php

declare(strict_types=1);

namespace App\Libraries\Exceptions;

use RuntimeException;

/**
 * An error that maps directly to a problem+json response.
 */
class ApiProblem extends RuntimeException
{
    /**
     * @param array<string, string> $headers extra response headers, e.g. Retry-After
     */
    public function __construct(
        public readonly int $status,
        public readonly string $title,
        string $detail = '',
        public readonly array $headers = [],
    ) {
        parent::__construct($detail, $status);
    }
}
