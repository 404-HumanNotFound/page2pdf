<?php

declare(strict_types=1);

namespace Page2Pdf\Client\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The package without Composer: a fresh PHP process that loads only autoload.php renders
 * through the default transport, and never needs the PSR interfaces.
 */
final class StandaloneAutoloadTest extends TestCase
{
    public function testAutoloadPhpAloneRendersAPdf(): void
    {
        $baseUrl  = FakePage2Pdf::start();
        $autoload = dirname(__DIR__) . '/autoload.php';
        $script   = <<<'PHP'
            require $argv[1];
            foreach (glob(dirname($argv[1]) . '/src/{,Transport/}*.php', GLOB_BRACE) as $file) {
                $class = 'Page2Pdf\\Client\\' . str_replace('/', '\\', substr($file, strlen(dirname($argv[1]) . '/src/'), -4));
                if ($class !== 'Page2Pdf\\Client\\Transport\\Psr18Transport' && ! class_exists($class) && ! interface_exists($class) && ! enum_exists($class)) {
                    exit("not loaded: $class\n");
                }
            }
            if (interface_exists('Psr\\Http\\Client\\ClientInterface')) {
                exit("PSR interfaces were loaded\n");
            }
            $client = new Page2Pdf\Client\Page2PdfClient($argv[2], $argv[3], 5);
            echo substr($client->renderHtml('<p>x</p>')->pdf(), 0, 5), ' ', $client->health()->isUp() ? 'up' : 'down';
            PHP;

        $process = proc_open(
            [PHP_BINARY, '-r', $script, $autoload, $baseUrl, FakePage2Pdf::KEY],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            sys_get_temp_dir(), // away from vendor/
        );
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        proc_close($process);

        $this->assertSame('%PDF- up', $out);
    }
}
