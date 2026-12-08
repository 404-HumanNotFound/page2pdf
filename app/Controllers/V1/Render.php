<?php

declare(strict_types=1);

namespace App\Controllers\V1;

use App\Libraries\Auth\Authenticator;
use App\Libraries\ConcurrencyLimiter;
use App\Libraries\DevHostResolver;
use App\Libraries\Exceptions\ApiProblem;
use App\Libraries\PdfStreamResponse;
use App\Libraries\Problem;
use App\Libraries\RateLimiter;
use App\Libraries\RenderRequest;
use App\Libraries\RequestId;
use CodeIgniter\Controller;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Page2Pdf;
use Page2Pdf\Renderer\Exception\InvalidOptionsException;
use Page2Pdf\Renderer\Exception\RendererException;
use Page2Pdf\Renderer\Exception\RendererUnavailableException;
use Page2Pdf\Renderer\Exception\RenderFailedException;
use Page2Pdf\Renderer\Exception\RenderTimeoutException;
use Page2Pdf\Renderer\Exception\UrlNotAllowedException;
use Page2Pdf\Renderer\Renderer;
use Page2Pdf\Renderer\StreamResult;
use Throwable;

/**
 * POST /v1/render: HTML or an allowed URL in, PDF streamed out.
 *
 * @property IncomingRequest $request
 */
class Render extends Controller
{
    public function index(): ResponseInterface
    {
        $started   = hrtime(true);
        $requestId = RequestId::from($this->request);
        $config    = config(Page2Pdf::class);
        $keyId     = '-';
        $bytesIn   = 0;

        try {
            if ($config->requireHttps && ! $this->request->isSecure()) {
                throw new ApiProblem(403, 'HTTPS Required', 'This API is only available over HTTPS.');
            }

            // Development only; fails closed (500) if set anywhere else.
            $devResolver = DevHostResolver::fromConfig($config);

            $max      = $config->maxBodyBytes();
            $declared = $this->request->getHeaderLine('Content-Length');
            if ($declared !== '' && ctype_digit($declared) && (int) $declared > $max) {
                throw self::tooLarge($config->maxBodyMb);
            }

            /** @var Authenticator $auth */
            $auth      = service('page2pdfAuthenticator');
            $principal = $auth->authenticate($this->request->getHeaderLine('Authorization') ?: null);
            $keyId     = $principal->id;

            $body    = (string) $this->request->getBody();
            $bytesIn = strlen($body);
            if ($bytesIn > $max) {
                throw self::tooLarge($config->maxBodyMb);
            }
            if (! str_starts_with(strtolower($this->request->getHeaderLine('Content-Type')), 'application/json')) {
                throw new ApiProblem(400, 'Bad Request', 'Content-Type must be application/json.');
            }

            (new RateLimiter(service('throttler')))->hit($principal->id, $principal->rateLimit);

            $render = RenderRequest::fromJson($body);
            unset($body);

            $policy = null;
            if ($render->type === RenderRequest::TYPE_URL) {
                $policy = $principal->urlPolicy($config->blockPrivateNetworks, $devResolver);
                // Refuse early, before taking a render slot. The renderer checks again.
                $policy->check((string) $render->url);
                if ($render->credentials !== null) {
                    $principal->assertCredentialsAllowed($render->credentials);
                }
                foreach ([$render->options->headerHtml, $render->options->footerHtml] as $template) {
                    if ($template !== null && Renderer::usesUrlPlaceholder($template)) {
                        throw new ApiProblem(400, 'Bad Request', 'The url placeholder is not allowed in header or footer templates for URL renders.');
                    }
                }
            }

            $slots = new ConcurrencyLimiter($config->lockDir, max(1, $config->maxConcurrency), $config->queueWait);
            if (! $slots->acquire()) {
                throw new ApiProblem(503, 'Service Unavailable', 'All render slots are busy. Try again shortly.', ['Retry-After' => '5']);
            }
        } catch (ApiProblem $p) {
            $this->logRequest($requestId, $keyId, '-', $bytesIn, 0, $started, $p->status, 'rejected');

            return Problem::apply($this->response, $p, $requestId);
        } catch (UrlNotAllowedException $e) {
            $this->logRequest($requestId, $keyId, 'url', $bytesIn, 0, $started, 403, 'rejected');

            return Problem::apply($this->response, new ApiProblem(403, 'Forbidden', $e->getMessage()), $requestId);
        }

        /** @var Renderer $renderer */
        $renderer = service('page2pdfRenderer');

        return new PdfStreamResponse(function (PdfStreamResponse $response) use ($renderer, $render, $policy, $slots, $config, $requestId, $keyId, $bytesIn, $started): void {
            ignore_user_abort(true);
            set_time_limit($config->renderTimeout + $config->transferTimeout + 30);

            $response->setHeader('X-Request-Id', $requestId);
            $response->setHeader('Content-Disposition', self::contentDisposition($render->options->filename));
            $response->setHeader('Cache-Control', 'no-store');

            $onStart = static fn (int $status, ?int $length) => $response->begin($length);
            $onChunk = static fn (string $chunk): bool => $response->write($chunk);

            try {
                $result = $render->type === RenderRequest::TYPE_URL
                    ? $renderer->streamUrl((string) $render->url, $policy, $render->options, $onStart, $onChunk, $requestId, $render->credentials)
                    : $renderer->streamHtml((string) $render->html, $render->assets, $render->options, $onStart, $onChunk, $requestId);

                $outcome = $result->outcome . ($result->error !== null ? ': ' . $result->error : '');
                $this->logRequest($requestId, $keyId, self::mode($render), $bytesIn, $result->bytes, $started, 200, $outcome, ! $result->isComplete());
            } catch (Throwable $e) {
                $problem = self::problemFor($e);
                $message = $render->credentials?->scrub($e->getMessage()) ?? $e->getMessage();
                $this->logRequest($requestId, $keyId, self::mode($render), $bytesIn, 0, $started, $problem->status, 'failed: ' . Renderer::redact($message), true);
                if (! $response->hasStarted()) {
                    $response->removeHeader('Content-Disposition');
                    Problem::apply($response, $problem, $requestId);
                    $response->sendProblem();
                }
            } finally {
                $slots->release();
            }
        });
    }

    /** Log label: the source type, plus credential counts (never names or values). */
    private static function mode(RenderRequest $render): string
    {
        return $render->credentials === null ? $render->type : $render->type . '+cred:' . $render->credentials->summary();
    }

    private static function problemFor(Throwable $e): ApiProblem
    {
        return match (true) {
            $e instanceof ApiProblem                   => $e,
            $e instanceof UrlNotAllowedException       => new ApiProblem(403, 'Forbidden', $e->getMessage()),
            $e instanceof InvalidOptionsException      => new ApiProblem(400, 'Bad Request', $e->getMessage()),
            $e instanceof RenderFailedException        => new ApiProblem(422, 'Unprocessable Content', $e->getMessage()),
            $e instanceof RenderTimeoutException       => new ApiProblem(504, 'Gateway Timeout', $e->getMessage()),
            $e instanceof RendererUnavailableException => new ApiProblem(502, 'Bad Gateway', 'The renderer is unavailable.'),
            $e instanceof RendererException            => new ApiProblem(500, 'Internal Server Error', 'The render could not be completed.'),
            default                                    => new ApiProblem(500, 'Internal Server Error', 'The render could not be completed.'),
        };
    }

    private static function tooLarge(int $mb): ApiProblem
    {
        return new ApiProblem(413, 'Content Too Large', "The request body is larger than $mb MB.");
    }

    public static function contentDisposition(string $filename): string
    {
        $ascii = preg_replace('/[^A-Za-z0-9._ -]/', '_', $filename) ?? 'document.pdf';
        $header = 'inline; filename="' . $ascii . '"';
        if ($ascii !== $filename) {
            $header .= "; filename*=UTF-8''" . rawurlencode($filename);
        }

        return $header;
    }

    /**
     * One line per request: request ID, key ID, sizes, duration and status only.
     * Never the document, the URL or the API key.
     */
    private function logRequest(string $requestId, string $keyId, string $mode, int $bytesIn, int $bytesOut, int $started, int $status, string $outcome, bool $failed = false): void
    {
        log_message($failed ? 'error' : 'info', 'render requestId={rid} key={key} mode={mode} in={in} out={out} ms={ms} status={status} outcome={outcome}', [
            'rid'     => $requestId,
            'key'     => $keyId,
            'mode'    => $mode,
            'in'      => $bytesIn,
            'out'     => $bytesOut,
            'ms'      => intdiv(hrtime(true) - $started, 1_000_000),
            'status'  => $status,
            'outcome' => $outcome,
        ]);
    }
}
