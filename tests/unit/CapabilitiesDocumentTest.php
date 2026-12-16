<?php

declare(strict_types=1);

use App\Libraries\Auth\Principal;
use App\Libraries\CapabilitiesDocument;
use App\Libraries\RequestId;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Page2Pdf;
use Page2Pdf\Renderer\Credentials;
use Page2Pdf\Renderer\Renderer;
use Page2Pdf\Renderer\RenderOptions;

/**
 * @internal
 */
final class CapabilitiesDocumentTest extends CIUnitTestCase
{
    private function config(): Page2Pdf
    {
        $config                       = new Page2Pdf();
        $config->maxBodyMb            = 7;
        $config->renderTimeout        = 40;
        $config->queueWait            = 12;
        $config->maxConcurrency       = 9;
        $config->pepper               = 'pepper-must-not-appear';
        $config->authConfig           = '/secret/path/auth.json';
        $config->rendererUrl          = 'http://renderer.internal:3000';
        $config->rendererUser         = 'gotenberg-user';
        $config->rendererPassword     = 'gotenberg-password';
        $config->blockPrivateNetworks = true;
        $config->devHostMap           = 'site.localhost=nginx';

        return $config;
    }

    private function principal(bool $credentials = true): Principal
    {
        return new Principal(
            'AbCdEfGhJkLm',
            'wq-invoices',
            ['^https://internal-host\.example\.com/.*$'],
            42,
            $credentials,
            ['Authorization'],
            ['ci_session'],
        );
    }

    public function testValuesComeFromTheEnforcingConstantsAndConfig(): void
    {
        $doc = CapabilitiesDocument::build($this->principal(), $this->config());

        $this->assertSame(CapabilitiesDocument::VERSION, $doc['version']);
        $this->assertSame(['maxLength' => RequestId::MAX_LENGTH, 'charset' => 'alnum._:-'], $doc['requestId']);
        $this->assertSame(7 * 1024 * 1024, $doc['request']['maxBodyBytes']);

        $this->assertSame(RenderOptions::KNOWN_KEYS, $doc['options']['keys']);
        $this->assertSame(RenderOptions::PAPER_SIZES, $doc['options']['paper']);
        $this->assertSame(RenderOptions::MARGIN_UNITS, $doc['options']['marginUnits']);
        $this->assertSame(RenderOptions::DEFAULT_MARGINS, $doc['options']['defaults']['margins']);

        $this->assertSame(Renderer::MAX_ASSETS, $doc['assets']['max']);
        $this->assertSame(Renderer::RESERVED_NAMES, $doc['assets']['reservedNames']);

        $this->assertSame(Credentials::MAX_HEADERS, $doc['credentials']['maxHeaders']);
        $this->assertSame(Credentials::MAX_COOKIES, $doc['credentials']['maxCookies']);
        $this->assertSame(Credentials::REFUSED_HEADERS, $doc['credentials']['refusedHeaders']);
        $this->assertSame(Credentials::REFUSED_PREFIXES, $doc['credentials']['refusedHeaderPrefixes']);

        $this->assertSame(['renderSeconds' => 40, 'queueWaitSeconds' => 12, 'suggestedClientSeconds' => 57], $doc['timeouts']);
    }

    public function testKeyPolicyIsTheCallersOwnWithoutTargets(): void
    {
        $doc = CapabilitiesDocument::build($this->principal(), $this->config());

        $this->assertSame([
            'id'                 => 'AbCdEfGhJkLm',
            'name'               => 'wq-invoices',
            'rateLimitPerMinute' => 42,
            'allowCredentials'   => true,
            'credentialHeaders'  => ['Authorization'],
            'credentialCookies'  => ['ci_session'],
        ], $doc['key']);
    }

    public function testKeyWithoutCredentialPermissionListsNoNames(): void
    {
        $doc = CapabilitiesDocument::build($this->principal(false), $this->config());

        $this->assertFalse($doc['key']['allowCredentials']);
        $this->assertSame([], $doc['key']['credentialHeaders']);
        $this->assertSame([], $doc['key']['credentialCookies']);
    }

    public function testNothingSensitiveIsPublished(): void
    {
        $json = json_encode(CapabilitiesDocument::build($this->principal(), $this->config()));

        foreach (['internal-host', 'allowed', 'argets', 'secretHash', 'pepper', '/secret/path', 'renderer.internal',
            'gotenberg-user', 'gotenberg-password', 'oncurrency', 'rivate', 'requireHttps', 'site.localhost', 'nginx'] as $needle) {
            $this->assertStringNotContainsString($needle, $json, "published: $needle");
        }
    }

    public function testRequestIdRuleMatchesThePublishedOne(): void
    {
        $this->assertTrue(RequestId::isValid(str_repeat('a', RequestId::MAX_LENGTH)));
        $this->assertFalse(RequestId::isValid(str_repeat('a', RequestId::MAX_LENGTH + 1)));
        $this->assertTrue(RequestId::isValid('Az09._:-'));
        $this->assertFalse(RequestId::isValid('a b'));
    }
}
