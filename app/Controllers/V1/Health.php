<?php

declare(strict_types=1);

namespace App\Controllers\V1;

use App\Libraries\RequestId;
use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use Page2Pdf\Renderer\Renderer;

/**
 * GET /v1/health: liveness and renderer reachability, for uptime monitoring.
 * Needs no API key and reveals nothing beyond up/down.
 */
class Health extends Controller
{
    public function index(): ResponseInterface
    {
        /** @var Renderer $renderer */
        $renderer = service('page2pdfRenderer');
        $health   = $renderer->health(5);

        if (! $health['up']) {
            log_message('error', 'health: renderer down ({detail})', ['detail' => Renderer::redact((string) $health['detail'])]);
        }

        return $this->response
            ->setStatusCode($health['up'] ? 200 : 503)
            ->setHeader('Cache-Control', 'no-store')
            ->setHeader('X-Request-Id', RequestId::from($this->request))
            ->setJSON([
                'status'   => $health['up'] ? 'ok' : 'degraded',
                'renderer' => $health['up'] ? 'up' : 'down',
            ]);
    }
}
