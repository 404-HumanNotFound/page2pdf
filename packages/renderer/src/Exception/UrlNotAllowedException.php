<?php

declare(strict_types=1);

namespace Page2Pdf\Renderer\Exception;

/**
 * The URL is not allowed by the policy (HTTP 403). Messages never contain the URL's query string.
 */
class UrlNotAllowedException extends RendererException
{
}
