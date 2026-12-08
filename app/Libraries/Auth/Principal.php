<?php

declare(strict_types=1);

namespace App\Libraries\Auth;

use App\Libraries\Exceptions\ApiProblem;
use Page2Pdf\Renderer\Credentials;
use Page2Pdf\Renderer\UrlPolicy;

/**
 * The authenticated caller and its policy. Whatever authenticates the request
 * (API key now, JWT later) produces one of these.
 */
final readonly class Principal
{
    /**
     * @param list<string> $allowedTargets
     * @param list<string> $credentialHeaders header names this caller may forward (matched case-insensitively)
     * @param list<string> $credentialCookies cookie names this caller may forward (matched exactly)
     */
    public function __construct(
        public string $id,
        public string $name,
        public array $allowedTargets,
        public int $rateLimit,
        public bool $allowCredentials = false,
        public array $credentialHeaders = [],
        public array $credentialCookies = [],
    ) {
    }

    /**
     * @param null|callable(string): list<string> $resolver host name → IP addresses (default: system DNS)
     */
    public function urlPolicy(bool $blockPrivateNetworks = false, ?callable $resolver = null): UrlPolicy
    {
        return new UrlPolicy($this->allowedTargets, $blockPrivateNetworks, $resolver);
    }

    /**
     * @throws ApiProblem 403 when this caller may not forward credentials at all;
     *                    400 naming the first header or cookie it may not forward
     */
    public function assertCredentialsAllowed(Credentials $credentials): void
    {
        if ($credentials->isEmpty()) {
            return;
        }
        if (! $this->allowCredentials) {
            throw new ApiProblem(403, 'Forbidden', 'This API key may not forward credentials.');
        }

        $allowedHeaders = array_map('strtolower', $this->credentialHeaders);
        foreach ($credentials->headerNames() as $name) {
            if (! in_array(strtolower($name), $allowedHeaders, true)) {
                throw new ApiProblem(400, 'Bad Request', "This API key may not forward the $name header.");
            }
        }
        foreach ($credentials->cookieNames() as $name) {
            if (! in_array($name, $this->credentialCookies, true)) {
                throw new ApiProblem(400, 'Bad Request', "This API key may not forward the $name cookie.");
            }
        }
    }
}
