<?php

declare(strict_types=1);

namespace Page2Pdf\Renderer;

use Page2Pdf\Renderer\Exception\ConfigurationException;

/**
 * Everything the renderer needs from the application. The package reads no
 * environment variables: the application passes these values in.
 */
final readonly class RendererConfig
{
    /**
     * @param string      $rendererUrl      Gotenberg base URL, e.g. http://127.0.0.1:3000
     * @param string|null $basicAuthUser    Gotenberg basic auth user name, if enabled
     * @param string|null $basicAuthPassword Gotenberg basic auth password, if enabled
     * @param int         $renderTimeout    Seconds Gotenberg may spend on one render (also caps waitFor)
     * @param int         $transferTimeout  Extra seconds allowed to relay the finished PDF to the caller
     * @param int         $connectTimeout   Seconds to wait for a connection to Gotenberg
     */
    public function __construct(
        public string $rendererUrl = 'http://127.0.0.1:3000',
        public ?string $basicAuthUser = null,
        public ?string $basicAuthPassword = null,
        public int $renderTimeout = 30,
        public int $transferTimeout = 120,
        public int $connectTimeout = 5,
    ) {
        $scheme = parse_url($rendererUrl, PHP_URL_SCHEME);
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new ConfigurationException('The renderer URL must be an http or https URL.');
        }
        if ($renderTimeout < 1 || $transferTimeout < 0 || $connectTimeout < 1) {
            throw new ConfigurationException('Renderer time limits must be positive.');
        }
        if (($basicAuthUser === null) !== ($basicAuthPassword === null)) {
            throw new ConfigurationException('Set both the renderer basic auth user name and password, or neither.');
        }
    }

    public function baseUrl(): string
    {
        return rtrim($this->rendererUrl, '/');
    }
}
