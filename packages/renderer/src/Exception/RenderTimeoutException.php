<?php

declare(strict_types=1);

namespace Page2Pdf\Renderer\Exception;

/**
 * The render did not finish within the time limit (HTTP 504).
 */
class RenderTimeoutException extends RendererException
{
}
