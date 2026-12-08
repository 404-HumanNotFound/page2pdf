<?php

declare(strict_types=1);

namespace Page2Pdf\Renderer\Tests;

use Page2Pdf\Renderer\Exception\InvalidOptionsException;
use Page2Pdf\Renderer\RenderOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RenderOptionsTest extends TestCase
{
    public function testDefaults(): void
    {
        $o = RenderOptions::fromArray([]);
        self::assertSame('A4', $o->paper);
        self::assertSame('portrait', $o->orientation);
        self::assertSame(['top' => '50mm', 'bottom' => '20mm', 'left' => '10mm', 'right' => '10mm'], $o->margins);
        self::assertTrue($o->printBackground);
        self::assertSame('load', $o->waitFor);
        self::assertSame('document.pdf', $o->filename);
    }

    public function testPartialMarginsKeepDefaults(): void
    {
        $o = RenderOptions::fromArray(['margins' => ['top' => '1in']]);
        self::assertSame('1in', $o->margins['top']);
        self::assertSame('20mm', $o->margins['bottom']);
    }

    public function testSelectorWait(): void
    {
        $o = RenderOptions::fromArray(['waitFor' => '#ready']);
        self::assertTrue($o->waitsForSelector());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalid(): iterable
    {
        yield 'unknown option'   => [['stages' => 'x']];
        yield 'cookies'          => [['cookies' => []]];
        yield 'extra headers'    => [['extraHttpHeaders' => []]];
        yield 'paper'            => [['paper' => 'A5']];
        yield 'orientation'      => [['orientation' => 'sideways']];
        yield 'margin unit'      => [['margins' => ['top' => '10']]];
        yield 'margin css'       => [['margins' => ['top' => 'calc(1px)']]];
        yield 'margin side'      => [['margins' => ['middle' => '1mm']]];
        yield 'margins list'     => [['margins' => ['1mm']]];
        yield 'background type'  => [['printBackground' => 'yes']];
        yield 'filename path'    => [['filename' => '../x.pdf']];
        yield 'filename ext'     => [['filename' => 'x.exe']];
        yield 'filename quote'   => [['filename' => 'a"b.pdf']];
        yield 'waitFor control'  => [['waitFor' => "a\nb"]];
        yield 'header type'      => [['headerHtml' => 1]];
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('invalid')]
    public function testInvalid(array $input): void
    {
        $this->expectException(InvalidOptionsException::class);
        RenderOptions::fromArray($input);
    }
}
