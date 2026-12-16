<?php

declare(strict_types=1);

namespace Page2Pdf\Client\Tests;

use RuntimeException;

/**
 * A stand-in page2pdf (Fixtures/fake-server.php) under `php -S` on a free loopback port.
 * Tests never talk to a real page2pdf.
 */
final class FakePage2Pdf
{
    public const KEY = 'p2p_testKeyId0001_sssssssssssssssssssssssssssssssssssssssssss';

    /** @var resource|null */
    private static $process;
    private static string $baseUrl = '';

    public static function start(): string
    {
        if (self::$baseUrl !== '' && is_resource(self::$process)) {
            return self::$baseUrl;
        }

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port   = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        self::$process = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__ . '/Fixtures/fake-server.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        self::$baseUrl = "http://127.0.0.1:{$port}";
        register_shutdown_function([self::class, 'stop']);

        for ($i = 0; $i < 50; $i++) {
            $connection = @fsockopen('127.0.0.1', $port);
            if ($connection !== false) {
                fclose($connection);

                return self::$baseUrl;
            }
            usleep(100_000);
        }

        throw new RuntimeException('Fake page2pdf did not start.');
    }

    public static function stop(): void
    {
        if (is_resource(self::$process)) {
            proc_terminate(self::$process);
            proc_close(self::$process);
        }
        self::$process = null;
        self::$baseUrl = '';
    }
}
