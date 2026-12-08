<?php

declare(strict_types=1);

use App\Controllers\V1\Render;
use App\Libraries\Exceptions\ApiProblem;
use App\Libraries\RenderRequest;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * @internal
 */
final class RenderRequestTest extends CIUnitTestCase
{
    public function testHtmlWithAssets(): void
    {
        $r = RenderRequest::fromJson(json_encode([
            'source'  => ['type' => 'html', 'html' => '<p>x</p>', 'assets' => ['logo.png' => base64_encode('PNG')]],
            'options' => ['paper' => 'Letter', 'filename' => 'report.pdf'],
        ]));
        $this->assertSame('html', $r->type);
        $this->assertSame(['logo.png' => 'PNG'], $r->assets);
        $this->assertSame('Letter', $r->options->paper);
    }

    public function testUrl(): void
    {
        $r = RenderRequest::fromJson('{"source":{"type":"url","url":"https://a.example.com/"}}');
        $this->assertSame('https://a.example.com/', $r->url);
    }

    public static function invalidBodies(): iterable
    {
        yield ['not json'];
        yield ['[]'];
        yield ['{"source":{"type":"pdf"}}'];
        yield ['{"source":{"type":"html","html":""}}'];
        yield ['{"source":{"type":"html","html":"x","cookies":[]}}'];
        yield ['{"source":{"type":"html","html":"x"},"stages":[]}'];
        yield ['{"source":{"type":"html","html":"x","assets":{"../a.png":"AA=="}}}'];
        yield ['{"source":{"type":"html","html":"x","assets":{"a.png":"***"}}}'];
        yield ['{"source":{"type":"html","html":"x"},"options":{"extraHttpHeaders":{}}}'];
        yield ['{"source":{"type":"url"}}'];
    }

    /**
     * @dataProvider invalidBodies
     */
    public function testInvalid(string $body): void
    {
        try {
            RenderRequest::fromJson($body);
            $this->fail('expected 400');
        } catch (ApiProblem $p) {
            $this->assertSame(400, $p->status);
        }
    }

    public function testContentDisposition(): void
    {
        $this->assertSame('inline; filename="report.pdf"', Render::contentDisposition('report.pdf'));
        $this->assertStringContainsString("filename*=UTF-8''r%C3%A9sum%C3%A9.pdf", Render::contentDisposition('résumé.pdf'));
    }
}
