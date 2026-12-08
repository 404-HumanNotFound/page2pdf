<?php

declare(strict_types=1);

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * page2pdf settings, read from the PAGE2PDF_* variables in .env.
 */
class Page2Pdf extends BaseConfig
{
    /** Internal Gotenberg address. */
    public string $rendererUrl = 'http://127.0.0.1:3000';

    /** JSON file with API keys and their policies. Keep it outside the web root. */
    public string $authConfig = '/config/auth.json';

    /** Secret used to HMAC API key secrets. Required. */
    public string $pepper = '';

    /** Request size limit in MB (keep equal to nginx client_max_body_size). */
    public int $maxBodyMb = 10;

    /** Seconds per render (keep equal to Gotenberg's --api-timeout). */
    public int $renderTimeout = 30;

    /** Extra seconds allowed to relay a finished PDF to a slow caller. */
    public int $transferTimeout = 120;

    /** Renders in flight across the whole host. */
    public int $maxConcurrency = 4;

    /** Seconds a request may wait for a free render slot before 503. */
    public int $queueWait = 10;

    public ?string $rendererUser = null;
    public ?string $rendererPassword = null;

    /** Refuse plain-HTTP requests (set false only for local development). */
    public bool $requireHttps = true;

    /** Also refuse URLs that resolve to private (RFC 1918 / ULA) addresses. */
    public bool $blockPrivateNetworks = false;

    /**
     * DEVELOPMENT ONLY: "host=target,…" pairs the URL check resolves as their
     * target, e.g. "wq-invoices.localhost=nginx" (see App\Libraries\DevHostResolver
     * and docker/compose.dev-lemp.yaml). Set outside development, every render fails.
     */
    public ?string $devHostMap = null;

    /** Directory for the concurrency lock files (no document data is written there). */
    public string $lockDir = WRITEPATH . 'locks';

    public function __construct()
    {
        parent::__construct();

        $this->rendererUrl          = self::str('PAGE2PDF_RENDERER_URL') ?? $this->rendererUrl;
        $this->authConfig           = self::str('PAGE2PDF_AUTH_CONFIG') ?? $this->authConfig;
        $this->pepper               = self::str('PAGE2PDF_PEPPER') ?? '';
        $this->maxBodyMb            = self::int('PAGE2PDF_MAX_BODY_MB') ?? $this->maxBodyMb;
        $this->renderTimeout        = self::int('PAGE2PDF_RENDER_TIMEOUT') ?? $this->renderTimeout;
        $this->transferTimeout      = self::int('PAGE2PDF_TRANSFER_TIMEOUT') ?? $this->transferTimeout;
        $this->maxConcurrency       = self::int('PAGE2PDF_MAX_CONCURRENCY') ?? $this->maxConcurrency;
        $this->queueWait            = self::int('PAGE2PDF_QUEUE_WAIT') ?? $this->queueWait;
        $this->rendererUser         = self::str('PAGE2PDF_RENDERER_USER');
        $this->rendererPassword     = self::str('PAGE2PDF_RENDERER_PASSWORD');
        $this->requireHttps         = self::bool('PAGE2PDF_REQUIRE_HTTPS') ?? $this->requireHttps;
        $this->blockPrivateNetworks = self::bool('PAGE2PDF_BLOCK_PRIVATE_NETWORKS') ?? $this->blockPrivateNetworks;
        $this->lockDir              = self::str('PAGE2PDF_LOCK_DIR') ?? $this->lockDir;
        $this->devHostMap           = self::str('PAGE2PDF_DEV_HOST_MAP');
    }

    public function maxBodyBytes(): int
    {
        return $this->maxBodyMb * 1024 * 1024;
    }

    private static function str(string $name): ?string
    {
        // CodeIgniter's env() turns "true", "false" and "null" into PHP values.
        $value = env($name);
        if ($value === null) {
            return null;
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private static function int(string $name): ?int
    {
        $value = self::str($name);

        return $value !== null && ctype_digit($value) ? (int) $value : null;
    }

    private static function bool(string $name): ?bool
    {
        $value = self::str($name);

        return $value === null ? null : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }
}
