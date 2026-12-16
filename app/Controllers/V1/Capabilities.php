<?php

declare(strict_types=1);

namespace App\Controllers\V1;

use App\Libraries\Auth\Authenticator;
use App\Libraries\CapabilitiesDocument;
use App\Libraries\Exceptions\ApiProblem;
use App\Libraries\Problem;
use App\Libraries\RateLimiter;
use App\Libraries\RequestId;
use CodeIgniter\Controller;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Page2Pdf;

/**
 * GET /v1/capabilities: the rules a render request must meet and the calling key's own
 * policy (see CapabilitiesDocument for what is and isn't published). Same authentication and
 * HTTPS rule as /v1/render; its own throttle bucket, so reading it never uses up renders.
 *
 * @property IncomingRequest $request
 */
class Capabilities extends Controller
{
    /** Reads per minute per key; clients cache the answer (max-age below). */
    public const RATE_LIMIT = 30;

    public const MAX_AGE = 300;

    public function index(): ResponseInterface
    {
        $started   = hrtime(true);
        $requestId = RequestId::from($this->request);
        $config    = config(Page2Pdf::class);
        $keyId     = '-';

        try {
            if ($config->requireHttps && ! $this->request->isSecure()) {
                throw new ApiProblem(403, 'HTTPS Required', 'This API is only available over HTTPS.');
            }

            /** @var Authenticator $auth */
            $auth      = service('page2pdfAuthenticator');
            $principal = $auth->authenticate($this->request->getHeaderLine('Authorization') ?: null);
            $keyId     = $principal->id;

            (new RateLimiter(service('throttler')))->hit($principal->id, self::RATE_LIMIT, 'caps', 'read its capabilities %d times a minute');
        } catch (ApiProblem $p) {
            $this->logRequest($requestId, $keyId, $p->status, $started);

            return Problem::apply($this->response, $p, $requestId);
        }

        $this->logRequest($requestId, $keyId, 200, $started);

        // removeHeader first: CodeIgniter's default no-cache value would otherwise be kept.
        return $this->response
            ->setStatusCode(200)
            ->removeHeader('Cache-Control')
            ->setHeader('Cache-Control', 'private, max-age=' . self::MAX_AGE)
            ->setHeader('X-Request-Id', $requestId)
            ->setJSON(CapabilitiesDocument::build($principal, $config));
    }

    private function logRequest(string $requestId, string $keyId, int $status, int $started): void
    {
        log_message($status === 200 ? 'info' : 'error', 'capabilities requestId={rid} key={key} ms={ms} status={status}', [
            'rid'    => $requestId,
            'key'    => $keyId,
            'ms'     => intdiv(hrtime(true) - $started, 1_000_000),
            'status' => $status,
        ]);
    }
}
