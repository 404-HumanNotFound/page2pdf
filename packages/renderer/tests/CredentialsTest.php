<?php

declare(strict_types=1);

namespace Page2Pdf\Renderer\Tests;

use Page2Pdf\Renderer\Credentials;
use Page2Pdf\Renderer\Exception\InvalidOptionsException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CredentialsTest extends TestCase
{
    private const SECRET = 'Bearer s3cr3t-token-value';

    public function testParsesHeadersAndCookies(): void
    {
        $c = Credentials::fromArray([
            'headers' => ['Authorization' => self::SECRET, 'X-Api-Key' => 'k1'],
            'cookies' => [['name' => 'ci_session', 'value' => 'abc123'], ['name' => 'pref', 'value' => 'x', 'path' => '/app']],
        ]);

        self::assertFalse($c->isEmpty());
        self::assertSame(['Authorization' => self::SECRET, 'X-Api-Key' => 'k1'], $c->headers());
        self::assertSame([['name' => 'ci_session', 'value' => 'abc123', 'path' => '/'], ['name' => 'pref', 'value' => 'x', 'path' => '/app']], $c->cookies());
        self::assertSame(['Authorization', 'X-Api-Key'], $c->headerNames());
        self::assertSame(['ci_session', 'pref'], $c->cookieNames());
        self::assertSame('h2c2', $c->summary());
    }

    public function testEmpty(): void
    {
        self::assertTrue(Credentials::fromArray([])->isEmpty());
        self::assertTrue(Credentials::fromArray(['headers' => [], 'cookies' => []])->isEmpty());
        self::assertTrue(Credentials::none()->isEmpty());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalid(): iterable
    {
        yield 'unknown field'        => [['headerz' => []]];
        yield 'headers as list'      => [['headers' => ['Bearer x']]];
        yield 'bad header name'      => [['headers' => ['Bad Name' => 'x']]];
        yield 'long header name'     => [['headers' => [str_repeat('a', 65) => 'x']]];
        yield 'host'                 => [['headers' => ['Host' => 'evil.example']]];
        yield 'cookie header'        => [['headers' => ['cookie' => 'a=b']]];
        yield 'proxy prefix'         => [['headers' => ['Proxy-Authorization' => 'x']]];
        yield 'sec prefix'           => [['headers' => ['Sec-Fetch-Site' => 'x']]];
        yield 'origin'               => [['headers' => ['Origin' => 'https://x']]];
        yield 'duplicate any case'   => [['headers' => ['X-A' => '1', 'x-a' => '2']]];
        yield 'empty value'          => [['headers' => ['X-A' => '']]];
        yield 'non-string value'     => [['headers' => ['X-A' => 1]]];
        yield 'crlf injection'       => [['headers' => ['X-A' => "x\r\nX-Evil: 1"]]];
        yield 'nul'                  => [['headers' => ['X-A' => "x\0"]]];
        yield 'scope injection'      => [['headers' => ['Authorization' => 'Bearer x;scope=.*']]];
        yield 'scope with spaces'    => [['headers' => ['Authorization' => 'Bearer x ; SCOPE = .*']]];
        yield 'long value'           => [['headers' => ['X-A' => str_repeat('a', 8193)]]];
        yield 'too many headers'     => [['headers' => array_combine(array_map(static fn (int $i): string => "X-$i", range(1, 11)), array_fill(0, 11, 'v'))]];
        yield 'cookies as object'    => [['cookies' => ['name' => 'a', 'value' => 'b']]];
        yield 'cookie not object'    => [['cookies' => ['a=b']]];
        yield 'cookie extra field'   => [['cookies' => [['name' => 'a', 'value' => 'b', 'domain' => 'evil.example']]]];
        yield 'cookie secure field'  => [['cookies' => [['name' => 'a', 'value' => 'b', 'secure' => false]]]];
        yield 'cookie bad name'      => [['cookies' => [['name' => 'a b', 'value' => 'b']]]];
        yield 'cookie missing value' => [['cookies' => [['name' => 'a']]]];
        yield 'cookie semicolon'     => [['cookies' => [['name' => 'a', 'value' => 'b; Domain=evil.example']]]];
        yield 'cookie comma'         => [['cookies' => [['name' => 'a', 'value' => 'b,c']]]];
        yield 'cookie space'         => [['cookies' => [['name' => 'a', 'value' => 'b c']]]];
        yield 'cookie quote'         => [['cookies' => [['name' => 'a', 'value' => 'b"']]]];
        yield 'cookie long value'    => [['cookies' => [['name' => 'a', 'value' => str_repeat('b', 4097)]]]];
        yield 'path relative'        => [['cookies' => [['name' => 'a', 'value' => 'b', 'path' => 'app']]]];
        yield 'path semicolon'       => [['cookies' => [['name' => 'a', 'value' => 'b', 'path' => '/;x']]]];
        yield 'duplicate cookie'     => [['cookies' => [['name' => 'a', 'value' => 'b'], ['name' => 'a', 'value' => 'c']]]];
        yield 'too many cookies'     => [['cookies' => array_map(static fn (int $i): array => ['name' => "c$i", 'value' => 'v'], range(1, 11))]];
    }

    #[DataProvider('invalid')]
    public function testRefuses(array $input): void
    {
        $this->expectException(InvalidOptionsException::class);
        Credentials::fromArray($input);
    }

    public function testSameCookieNameOnDifferentPathsIsAllowed(): void
    {
        $c = Credentials::fromArray(['cookies' => [['name' => 'a', 'value' => '1', 'path' => '/x'], ['name' => 'a', 'value' => '2', 'path' => '/y']]]);
        self::assertSame(['a'], $c->cookieNames());
    }

    public function testErrorsNeverQuoteValues(): void
    {
        foreach ([
            ['headers' => ['Authorization' => self::SECRET . ';scope=.*']],
            ['headers' => ['Authorization' => self::SECRET . "\r\n"]],
            ['cookies' => [['name' => 'sid', 'value' => 's3cr3t-token-value;']]],
        ] as $input) {
            try {
                Credentials::fromArray($input);
                self::fail('expected exception');
            } catch (InvalidOptionsException $e) {
                self::assertStringNotContainsString('s3cr3t', $e->getMessage());
            }
        }
    }

    public function testValuesStayOutOfDumpsAndSerialisation(): void
    {
        $c = Credentials::fromArray(['headers' => ['Authorization' => self::SECRET], 'cookies' => [['name' => 'sid', 'value' => 'cookie-s3cr3t']]]);

        self::assertStringNotContainsString('s3cr3t', print_r($c, true));
        ob_start();
        var_dump($c);
        self::assertStringNotContainsString('s3cr3t', (string) ob_get_clean());

        $this->expectException(\LogicException::class);
        serialize($c);
    }

    public function testScrub(): void
    {
        $c = Credentials::fromArray(['headers' => ['Authorization' => self::SECRET], 'cookies' => [['name' => 'sid', 'value' => 'cookie-s3cr3t']]]);

        self::assertSame(['Bearer s3cr3t-token-value', 'cookie-s3cr3t'], $c->secrets());
        self::assertSame(
            "got '{\"Authorization\":\"[credential];scope=x\"}' and [credential]",
            $c->scrub("got '{\"Authorization\":\"" . self::SECRET . ";scope=x\"}' and cookie-s3cr3t"),
        );
    }
}
