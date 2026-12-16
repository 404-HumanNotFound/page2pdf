<?php

declare(strict_types=1);

namespace App\Controllers\V1;

use App\Libraries\Exceptions\ApiProblem;
use App\Libraries\Problem;
use App\Libraries\RequestId;
use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Unknown routes answer with problem+json rather than an HTML page.
 */
class NotFound extends Controller
{
    public function index(): ResponseInterface
    {
        return Problem::apply(
            $this->response,
            new ApiProblem(404, 'Not Found', 'Use POST /v1/render, GET /v1/health or GET /v1/capabilities.'),
            RequestId::from($this->request),
        );
    }
}
