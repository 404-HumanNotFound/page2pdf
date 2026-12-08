<?php

declare(strict_types=1);

namespace Page2Pdf\Renderer\Exception;

/**
 * The application passed an invalid configuration, such as a broken allow-list pattern. Fail closed.
 */
class ConfigurationException extends RendererException
{
}
