<?php

declare(strict_types=1);

namespace App\Libraries;

use Closure;
use CodeIgniter\HTTP\Response;
use Config\App;

/**
 * A response whose body is produced while it is sent: the PDF is relayed from
 * Gotenberg chunk by chunk, never held whole in memory or written to a file.
 *
 * CodeIgniter calls send() once, after the controller and filters have run.
 * The job decides the status: it either calls begin() and write() for a PDF,
 * or sendProblem() if the render failed before any byte was sent.
 */
final class PdfStreamResponse extends Response
{
    private bool $started = false;

    /**
     * @param Closure(self): void $job
     */
    public function __construct(private readonly Closure $job)
    {
        parent::__construct(config(App::class));
    }

    public function send()
    {
        ($this->job)($this);

        return $this;
    }

    public function hasStarted(): bool
    {
        return $this->started;
    }

    /**
     * Sends the 200 headers, with Gotenberg's Content-Length so the caller can
     * detect a short PDF.
     */
    public function begin(?int $contentLength): void
    {
        self::disableBuffering();

        $this->setStatusCode(200);
        $this->setHeader('Content-Type', 'application/pdf');
        if ($contentLength !== null) {
            $this->setHeader('Content-Length', (string) $contentLength);
        }
        $this->setHeader('X-Accel-Buffering', 'no');
        $this->sendHeaders();
        $this->sendCookies();
        flush();

        $this->started = true;
    }

    /**
     * Sends one chunk. Returns false once the caller has gone away.
     */
    public function write(string $chunk): bool
    {
        echo $chunk;
        flush();

        return connection_aborted() === 0 && connection_status() === CONNECTION_NORMAL;
    }

    /**
     * Sends this response as an ordinary (problem+json) response.
     */
    public function sendProblem(): void
    {
        parent::send();
    }

    private static function disableBuffering(): void
    {
        @ini_set('zlib.output_compression', '0');
        @ini_set('output_buffering', '0');
        @ini_set('implicit_flush', '1');
        while (ob_get_level() > 0) {
            if (! @ob_end_clean()) {
                break;
            }
        }
    }
}
