<?php

declare(strict_types=1);

namespace App\Libraries\Auth;

use Page2Pdf\Renderer\UrlPolicy;

/**
 * The authenticated caller and its policy. Whatever authenticates the request
 * (API key now, JWT later) produces one of these.
 */
final readonly class Principal
{
    /**
     * @param list<string> $allowedTargets
     */
    public function __construct(
        public string $id,
        public string $name,
        public array $allowedTargets,
        public int $rateLimit,
    ) {
    }

    public function urlPolicy(bool $blockPrivateNetworks = false): UrlPolicy
    {
        return new UrlPolicy($this->allowedTargets, $blockPrivateNetworks);
    }
}
