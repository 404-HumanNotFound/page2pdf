<?php

/**
 * Autoloader for projects without Composer:
 *
 *     require '/path/to/page2pdf-client/autoload.php';
 *
 * Loads Page2Pdf\Client\* from src/ (PSR-4). With Composer, use vendor/autoload.php instead.
 * Psr18Transport also needs the PSR-18/PSR-17 interfaces and an implementation, loaded by the
 * project itself; nothing else in the package does.
 */

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'Page2Pdf\\Client\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }

    $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
