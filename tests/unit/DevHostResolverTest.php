<?php

declare(strict_types=1);

use App\Libraries\DevHostResolver;
use App\Libraries\Exceptions\ApiProblem;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Page2Pdf;
use Page2Pdf\Renderer\Exception\UrlNotAllowedException;
use Page2Pdf\Renderer\UrlPolicy;

/**
 * @internal
 */
final class DevHostResolverTest extends CIUnitTestCase
{
    /** A fake DNS: nginx is the lemp container, every *.localhost is loopback. */
    private static function dns(string $host): array
    {
        return match (true) {
            $host === 'nginx'                     => ['172.18.0.6'],
            $host === 'loopy'                     => ['127.0.0.1'],
            str_ends_with($host, '.localhost')    => ['127.0.0.1'],
            default                               => ['93.184.216.34'],
        };
    }

    private static function config(?string $map): Page2Pdf
    {
        $config             = new Page2Pdf();
        $config->devHostMap = $map;

        return $config;
    }

    public function testParse(): void
    {
        $this->assertSame(
            ['wq-invoices.localhost' => 'nginx', 'cs.localhost' => '172.18.0.6'],
            DevHostResolver::parse(' WQ-Invoices.localhost = nginx , cs.localhost=172.18.0.6,'),
        );
    }

    public static function invalidMaps(): iterable
    {
        yield 'empty'        => [' , '];
        yield 'no target'    => ['wq-invoices.localhost'];
        yield 'two equals'   => ['a.localhost=b=c'];
        yield 'bad host'     => ['wq invoices.localhost=nginx'];
        yield 'bad target'   => ['a.localhost=ngi_nx'];
        yield 'wildcard'     => ['*.localhost=nginx'];
        yield 'url target'   => ['a.localhost=https://nginx'];
        yield 'duplicate'    => ['a.localhost=nginx,A.localhost=other'];
    }

    /**
     * @dataProvider invalidMaps
     */
    public function testParseRefuses(string $spec): void
    {
        $this->expectException(InvalidArgumentException::class);
        DevHostResolver::parse($spec);
    }

    public function testMappedHostResolvesAsItsTarget(): void
    {
        $r = new DevHostResolver(['wq-invoices.localhost' => 'nginx', 'ip.localhost' => '172.18.0.9'], self::dns(...));

        $this->assertSame(['172.18.0.6'], $r('wq-invoices.localhost'));
        $this->assertSame(['172.18.0.6'], $r('WQ-Invoices.localhost.'));
        $this->assertSame(['172.18.0.9'], $r('ip.localhost'));
        $this->assertSame(['127.0.0.1'], $r('other.localhost'));
        $this->assertSame(['93.184.216.34'], $r('example.com'));
    }

    public function testUrlPolicyAcceptsMappedHostAndStillRefusesLoopback(): void
    {
        $r      = new DevHostResolver(['wq-invoices.localhost' => 'nginx', 'bad.localhost' => 'loopy'], self::dns(...));
        $policy = new UrlPolicy(['^https://[a-z-]+\.localhost/.*$'], false, $r);

        $this->assertSame('https://wq-invoices.localhost/invoices', $policy->check('https://wq-invoices.localhost/invoices'));

        foreach (['https://other.localhost/', 'https://bad.localhost/'] as $url) {
            try {
                $policy->check($url);
                $this->fail("$url should be refused");
            } catch (UrlNotAllowedException $e) {
                $this->assertStringContainsString('loopback', $e->getMessage());
            }
        }

        // With private networks blocked, the mapped private address is refused too.
        $this->expectException(UrlNotAllowedException::class);
        (new UrlPolicy(['^https://[a-z-]+\.localhost/.*$'], true, $r))->check('https://wq-invoices.localhost/');
    }

    public function testFromConfig(): void
    {
        $this->assertNull(DevHostResolver::fromConfig(self::config(null), 'production'));
        $this->assertSame(['wq-invoices.localhost' => 'nginx'], DevHostResolver::fromConfig(self::config('wq-invoices.localhost=nginx'), 'development')->map());
    }

    public function testFailsClosedOutsideDevelopmentOrWhenInvalid(): void
    {
        foreach ([['wq-invoices.localhost=nginx', 'production'], ['wq-invoices.localhost=nginx', 'testing'], ['not valid', 'development']] as [$map, $env]) {
            try {
                DevHostResolver::fromConfig(self::config($map), $env);
                $this->fail("expected 500 for $map in $env");
            } catch (ApiProblem $p) {
                $this->assertSame(500, $p->status);
            }
        }
    }

    public function testConfigReadsTheEnvironmentVariable(): void
    {
        putenv('PAGE2PDF_DEV_HOST_MAP=wq-invoices.localhost=nginx');
        $_ENV['PAGE2PDF_DEV_HOST_MAP'] = $_SERVER['PAGE2PDF_DEV_HOST_MAP'] = 'wq-invoices.localhost=nginx';
        try {
            $this->assertSame('wq-invoices.localhost=nginx', (new Page2Pdf())->devHostMap);
        } finally {
            putenv('PAGE2PDF_DEV_HOST_MAP');
            unset($_ENV['PAGE2PDF_DEV_HOST_MAP'], $_SERVER['PAGE2PDF_DEV_HOST_MAP']);
        }
        $this->assertNull((new Page2Pdf())->devHostMap);
    }
}
