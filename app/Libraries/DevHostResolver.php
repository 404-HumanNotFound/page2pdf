<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Libraries\Exceptions\ApiProblem;
use Closure;
use Config\Page2Pdf;
use Page2Pdf\Renderer\UrlPolicy;

/**
 * DEVELOPMENT ONLY. Lets the URL check see dev sites the way Gotenberg does.
 *
 * In lemp-development, every https://<site>.localhost name resolves to
 * 127.0.0.1 inside the PHP containers, and UrlPolicy always refuses loopback.
 * PAGE2PDF_DEV_HOST_MAP ("wq-invoices.localhost=nginx,cs.localhost=nginx")
 * resolves each listed host as its target instead (here, the nginx container's
 * private address), matching Gotenberg's --chromium-host-resolver-rules in
 * docker/compose.dev-lemp.yaml. The result still goes through UrlPolicy's
 * address checks: loopback, link-local and metadata stay refused, and private
 * addresses pass only while PAGE2PDF_BLOCK_PRIVATE_NETWORKS is off.
 *
 * Honoured only when CI_ENVIRONMENT is development. Set anywhere else, every
 * render fails closed (500).
 */
final class DevHostResolver
{
    private const HOST = '/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/D';

    /** @var Closure(string): list<string> */
    private Closure $base;

    /**
     * @param array<string, string>                 $map  lowercase host => target host name or IP
     * @param null|callable(string): list<string>   $base resolver for targets and unmapped hosts
     */
    public function __construct(private readonly array $map, ?callable $base = null)
    {
        $this->base = $base !== null ? Closure::fromCallable($base) : UrlPolicy::systemResolver(...);
    }

    /**
     * The resolver to use for this request, or null when no map is set.
     *
     * @throws ApiProblem 500 when a map is set outside development or cannot be parsed
     */
    public static function fromConfig(Page2Pdf $config, string $environment = ENVIRONMENT): ?self
    {
        if ($config->devHostMap === null) {
            return null;
        }
        if ($environment !== 'development') {
            throw self::misconfigured('PAGE2PDF_DEV_HOST_MAP is set outside development.');
        }

        try {
            return new self(self::parse($config->devHostMap));
        } catch (\InvalidArgumentException $e) {
            throw self::misconfigured($e->getMessage());
        }
    }

    /**
     * @return array<string, string>
     *
     * @throws \InvalidArgumentException
     */
    public static function parse(string $spec): array
    {
        $map = [];
        foreach (explode(',', $spec) as $i => $pair) {
            $pair = trim($pair);
            if ($pair === '') {
                continue;
            }
            $parts = explode('=', $pair);
            if (count($parts) !== 2) {
                throw new \InvalidArgumentException("PAGE2PDF_DEV_HOST_MAP entry #$i must be host=target.");
            }
            $host   = strtolower(rtrim(trim($parts[0]), '.'));
            $target = strtolower(trim($parts[1]));
            if (preg_match(self::HOST, $host) !== 1) {
                throw new \InvalidArgumentException("PAGE2PDF_DEV_HOST_MAP entry #$i has an invalid host.");
            }
            if (preg_match(self::HOST, $target) !== 1 && filter_var(trim($target, '[]'), FILTER_VALIDATE_IP) === false) {
                throw new \InvalidArgumentException("PAGE2PDF_DEV_HOST_MAP entry #$i has an invalid target.");
            }
            if (isset($map[$host])) {
                throw new \InvalidArgumentException("PAGE2PDF_DEV_HOST_MAP maps $host twice.");
            }
            $map[$host] = $target;
        }
        if ($map === []) {
            throw new \InvalidArgumentException('PAGE2PDF_DEV_HOST_MAP is empty.');
        }

        return $map;
    }

    /** @return list<string> */
    public function __invoke(string $host): array
    {
        $target = $this->map[strtolower(rtrim($host, '.'))] ?? $host;
        if (filter_var(trim($target, '[]'), FILTER_VALIDATE_IP) !== false) {
            return [trim($target, '[]')];
        }

        return ($this->base)($target);
    }

    /** @return array<string, string> */
    public function map(): array
    {
        return $this->map;
    }

    private static function misconfigured(string $reason): ApiProblem
    {
        log_message('critical', 'page2pdf dev host map error: {reason}', ['reason' => $reason]);

        return new ApiProblem(500, 'Server misconfigured', 'The service cannot render right now.');
    }
}
