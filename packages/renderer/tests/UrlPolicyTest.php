<?php

declare(strict_types=1);

namespace Page2Pdf\Renderer\Tests;

use Page2Pdf\Renderer\Exception\ConfigurationException;
use Page2Pdf\Renderer\Exception\UrlNotAllowedException;
use Page2Pdf\Renderer\UrlPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UrlPolicyTest extends TestCase
{
    private const TARGETS = [
        '^https://[a-z0-9-]+\.example\.com/.*$',
        '^https://[a-z0-9-]+\.example\.net/.*$',
    ];

    private function policy(array $targets = self::TARGETS, string $ip = '93.184.216.34', bool $private = false): UrlPolicy
    {
        return new UrlPolicy($targets, $private, static fn (string $host): array => [$ip]);
    }

    public function testAllowsAndNormalises(): void
    {
        self::assertSame(
            'https://app.example.com/report?id=1&access_token=x',
            $this->policy()->check('HTTPS://App.Example.COM:443/report?id=1&access_token=x'),
        );
        self::assertSame('https://app.example.com/', $this->policy()->check('https://app.example.com'));
    }

    /** @return iterable<string, array{string}> */
    public static function refusedUrls(): iterable
    {
        yield 'http'               => ['http://app.example.com/'];
        yield 'ftp'                => ['ftp://app.example.com/'];
        yield 'file'               => ['file:///etc/passwd'];
        yield 'userinfo'           => ['https://user:pw@app.example.com/'];
        yield 'other port'         => ['https://app.example.com:8443/'];
        yield 'bare domain'        => ['https://example.com/'];
        yield 'two levels'         => ['https://a.b.example.com/'];
        yield 'suffix attack'      => ['https://app.example.com.evil.org/'];
        yield 'dot as any char'    => ['https://evilexample.com/'];
        yield 'trailing newline'   => ["https://app.example.com/\n"];
        yield 'space'              => ['https://app.example.com/a b'];
        yield 'not allowed host'   => ['https://app.other.com/'];
        yield 'garbage'            => ['not a url'];
    }

    #[DataProvider('refusedUrls')]
    public function testRefuses(string $url): void
    {
        $this->expectException(UrlNotAllowedException::class);
        $this->policy()->check($url);
    }

    public function testUnescapedDotPatternIsLoose(): void
    {
        // Documented pitfall: an unescaped dot matches any character.
        $loose = $this->policy(['^https://[a-z0-9-]+.example.com/.*$']);
        self::assertTrue($loose->matches('https://evilxexample.com/'));
    }

    public function testEmptyListAllowsNothing(): void
    {
        $this->expectException(UrlNotAllowedException::class);
        $this->policy([])->check('https://app.example.com/');
    }

    /** @return iterable<string, array{string}> */
    public static function blockedAddresses(): iterable
    {
        foreach (['127.0.0.1', '127.1.2.3', '0.0.0.0', '169.254.169.254', '::1', 'fe80::1', '::ffff:127.0.0.1', '::ffff:169.254.169.254', 'fd00:ec2::254', '100.100.100.200'] as $ip) {
            yield $ip => [$ip];
        }
    }

    #[DataProvider('blockedAddresses')]
    public function testRefusesInternalResolution(string $ip): void
    {
        $this->expectException(UrlNotAllowedException::class);
        $this->policy(ip: $ip)->check('https://app.example.com/');
    }

    public function testPrivateRangesOnlyWhenAsked(): void
    {
        self::assertSame('https://app.example.com/', $this->policy(ip: '10.1.2.3')->check('https://app.example.com/'));
        $this->expectException(UrlNotAllowedException::class);
        $this->policy(ip: '10.1.2.3', private: true)->check('https://app.example.com/');
    }

    public function testIpLiteralHosts(): void
    {
        $any = $this->policy(['^https://.*$']);
        $this->expectException(UrlNotAllowedException::class);
        $any->check('https://169.254.169.254/latest/meta-data/');
    }

    public function testNumericHostForms(): void
    {
        $this->expectException(UrlNotAllowedException::class);
        $this->policy(['^https://.*$'])->check('https://2130706433/');
    }

    public function testUnresolvableHost(): void
    {
        $policy = new UrlPolicy(self::TARGETS, false, static fn (): array => []);
        $this->expectException(UrlNotAllowedException::class);
        $policy->check('https://app.example.com/');
    }

    public function testInvalidPatternFailsClosed(): void
    {
        $this->expectException(ConfigurationException::class);
        new UrlPolicy(['^https://(unclosed']);
    }

    public function testDollarMatchesOnlyAtEnd(): void
    {
        $p = $this->policy(['^https://app\.example\.com/x$']);
        self::assertTrue($p->matches('https://app.example.com/x'));
        self::assertFalse($p->matches("https://app.example.com/x\n"));
    }

    public function testExceptionMessagesNeverContainQuery(): void
    {
        try {
            $this->policy()->check('https://app.other.com/?access_token=SECRET');
            self::fail('expected refusal');
        } catch (UrlNotAllowedException $e) {
            self::assertStringNotContainsString('SECRET', $e->getMessage());
        }
    }
}
