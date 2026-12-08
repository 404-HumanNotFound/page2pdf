<?php

declare(strict_types=1);

namespace App\Libraries\Auth;

use App\Libraries\Exceptions\ApiProblem;

/**
 * The single seam for authentication, so JWT can be added later beside API keys.
 */
interface Authenticator
{
    /**
     * @param string|null $authorization the raw Authorization header
     *
     * @throws ApiProblem 401 for a missing, unknown or disabled credential;
     *                    500 when the configuration cannot be read (fail closed)
     */
    public function authenticate(?string $authorization): Principal;
}
