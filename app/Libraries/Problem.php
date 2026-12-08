<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Libraries\Exceptions\ApiProblem;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Writes RFC 9457 application/problem+json error bodies.
 */
final class Problem
{
    private const TYPES = [
        400 => 'invalid-request',
        401 => 'unauthorized',
        403 => 'target-not-allowed',
        404 => 'not-found',
        413 => 'request-too-large',
        422 => 'render-failed',
        429 => 'rate-limited',
        500 => 'server-error',
        502 => 'renderer-error',
        503 => 'unavailable',
        504 => 'render-timeout',
    ];

    public static function apply(ResponseInterface $response, ApiProblem $problem, string $requestId): ResponseInterface
    {
        $body = [
            'type'      => 'urn:page2pdf:problem:' . (self::TYPES[$problem->status] ?? 'error'),
            'title'     => $problem->title,
            'status'    => $problem->status,
            'detail'    => $problem->getMessage(),
            'requestId' => $requestId,
        ];

        $response->setStatusCode($problem->status)
            ->setHeader('Content-Type', 'application/problem+json')
            ->setHeader('X-Request-Id', $requestId)
            ->setHeader('Cache-Control', 'no-store')
            ->setBody((string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        foreach ($problem->headers as $name => $value) {
            $response->setHeader($name, $value);
        }

        return $response;
    }
}
