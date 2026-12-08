<?php

namespace Config;

use App\Libraries\Auth\ApiKeyAuthenticator;
use App\Libraries\Auth\Authenticator;
use CodeIgniter\Config\BaseService;
use Page2Pdf\Renderer\Renderer;
use Page2Pdf\Renderer\RendererConfig;

/**
 * Services Configuration file.
 *
 * Services are simply other classes/libraries that the system uses
 * to do its job. This is used by CodeIgniter to allow the core of the
 * framework to be swapped out easily without affecting the usage within
 * the rest of your application.
 *
 * This file holds any application-specific services, or service overrides
 * that you might need. An example has been included with the general
 * method format you should use for your service methods. For more examples,
 * see the core Services file at system/Config/Services.php.
 */
class Services extends BaseService
{
    /**
     * The page2pdf renderer, configured from the PAGE2PDF_* settings.
     */
    public static function page2pdfRenderer(bool $getShared = true): Renderer
    {
        if ($getShared) {
            return static::getSharedInstance('page2pdfRenderer');
        }

        $config = config(Page2Pdf::class);

        return new Renderer(new RendererConfig(
            rendererUrl: $config->rendererUrl,
            basicAuthUser: $config->rendererUser,
            basicAuthPassword: $config->rendererPassword,
            renderTimeout: $config->renderTimeout,
            transferTimeout: $config->transferTimeout,
        ));
    }

    /**
     * Authentication for render calls. Swap this to add JWT later.
     */
    public static function page2pdfAuthenticator(bool $getShared = true): Authenticator
    {
        if ($getShared) {
            return static::getSharedInstance('page2pdfAuthenticator');
        }

        $config = config(Page2Pdf::class);

        return new ApiKeyAuthenticator($config->authConfig, $config->pepper);
    }
}
