<?php

declare(strict_types=1);

namespace App\Libraries;

use CodeIgniter\HTTP\RequestInterface;

/**
 * Uses the caller's X-Request-Id when it is safe to echo and log, otherwise
 * generates one.
 */
final class RequestId
{
    public static function from(RequestInterface $request): string
    {
        $given = $request->getHeaderLine('X-Request-Id');
        if ($given !== '' && preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $given) === 1) {
            return $given;
        }

        return bin2hex(random_bytes(16));
    }
}
