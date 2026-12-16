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
    public const MAX_LENGTH = 128;
    /** Published name of the allowed characters: letters, digits, dot, underscore, colon, dash. */
    public const CHARSET = 'alnum._:-';

    public static function isValid(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9._:-]{1,' . self::MAX_LENGTH . '}$/D', $id) === 1;
    }

    public static function from(RequestInterface $request): string
    {
        $given = $request->getHeaderLine('X-Request-Id');
        if ($given !== '' && self::isValid($given)) {
            return $given;
        }

        return bin2hex(random_bytes(16));
    }
}
