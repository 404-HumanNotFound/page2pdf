<?php

declare(strict_types=1);

use App\Libraries\Auth\ApiKeyAuthenticator;
use App\Libraries\Exceptions\ApiProblem;
use CodeIgniter\Test\CIUnitTestCase;
use Page2Pdf\Renderer\Credentials;

/**
 * @internal
 */
final class ApiKeyAuthenticatorTest extends CIUnitTestCase
{
    private const PEPPER = 'test-pepper';
    private const ID     = 'k7Qm2xR9aLpT';
    private string $secret;
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->file   = tempnam(sys_get_temp_dir(), 'auth');
        $this->write([$this->entry()]);
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    private function entry(array $over = []): array
    {
        return $over + [
            'id'              => self::ID,
            'name'            => 'reporting-app',
            'secretHash'      => hash_hmac('sha256', $this->secret, self::PEPPER),
            'allowed-targets' => ['^https://[a-z0-9-]+\.example\.com/.*$'],
            'rateLimit'       => 30,
            'enabled'         => true,
        ];
    }

    private function write(array $keys): void
    {
        file_put_contents($this->file, json_encode(['keys' => $keys]));
    }

    private function auth(?string $header, string $pepper = self::PEPPER): \App\Libraries\Auth\Principal
    {
        return (new ApiKeyAuthenticator($this->file, $pepper))->authenticate($header);
    }

    private function key(): string
    {
        return 'p2p_' . self::ID . '_' . $this->secret;
    }

    private function assertStatus(int $status, callable $fn): void
    {
        try {
            $fn();
            $this->fail("expected $status");
        } catch (ApiProblem $p) {
            $this->assertSame($status, $p->status);
        }
    }

    public function testValidKey(): void
    {
        $p = $this->auth('Bearer ' . $this->key());
        $this->assertSame(self::ID, $p->id);
        $this->assertSame(30, $p->rateLimit);
        $this->assertSame(['^https://[a-z0-9-]+\.example\.com/.*$'], $p->allowedTargets);
    }

    public function testMissingWrongAndMalformed(): void
    {
        $this->assertStatus(401, fn () => $this->auth(null));
        $this->assertStatus(401, fn () => $this->auth('Basic abc'));
        $this->assertStatus(401, fn () => $this->auth('Bearer nonsense'));
        $this->assertStatus(401, fn () => $this->auth('Bearer p2p_' . self::ID . '_' . str_repeat('A', 43)));
        $this->assertStatus(401, fn () => $this->auth('Bearer p2p_AAAAAAAAAAAA_' . $this->secret));
        $this->assertStatus(401, fn () => $this->auth('Bearer ' . $this->key(), 'other-pepper'));
    }

    public function testDisabledAndRemovedTakeEffectImmediately(): void
    {
        $this->write([$this->entry(['enabled' => false])]);
        $this->assertStatus(401, fn () => $this->auth('Bearer ' . $this->key()));
        $this->write([]);
        $this->assertStatus(401, fn () => $this->auth('Bearer ' . $this->key()));
    }

    public function testFailsClosed(): void
    {
        file_put_contents($this->file, '{not json');
        $this->assertStatus(500, fn () => $this->auth('Bearer ' . $this->key()));

        $this->write([$this->entry(['allowed-targets' => ['^https://(broken']])]);
        $this->assertStatus(500, fn () => $this->auth('Bearer ' . $this->key()));

        $this->write([$this->entry(['secretHash' => 'plaintext'])]);
        $this->assertStatus(500, fn () => $this->auth('Bearer ' . $this->key()));

        unlink($this->file);
        $this->assertStatus(500, fn () => $this->auth('Bearer ' . $this->key()));
    }

    public function testCredentialPolicyDefaultsToNothing(): void
    {
        $p = $this->auth('Bearer ' . $this->key());
        $this->assertFalse($p->allowCredentials);
        $this->assertSame([], $p->credentialHeaders);
        $this->assertSame([], $p->credentialCookies);
        $p->assertCredentialsAllowed(Credentials::none());
        $this->assertStatus(403, static fn () => $p->assertCredentialsAllowed(Credentials::fromArray(['headers' => ['Authorization' => 'Bearer t']])));
    }

    public function testCredentialPolicy(): void
    {
        $this->write([$this->entry(['allow-credentials' => true, 'credential-headers' => ['Authorization'], 'credential-cookies' => ['ci_session']])]);
        $p = $this->auth('Bearer ' . $this->key());

        $this->assertTrue($p->allowCredentials);
        // Header names match case-insensitively, cookie names exactly.
        $p->assertCredentialsAllowed(Credentials::fromArray(['headers' => ['authorization' => 'Bearer t'], 'cookies' => [['name' => 'ci_session', 'value' => 'v']]]));
        $this->assertStatus(400, static fn () => $p->assertCredentialsAllowed(Credentials::fromArray(['headers' => ['X-Api-Key' => 'k']])));
        $this->assertStatus(400, static fn () => $p->assertCredentialsAllowed(Credentials::fromArray(['cookies' => [['name' => 'CI_SESSION', 'value' => 'v']]])));
    }

    public function testListedNamesWithoutAllowCredentialsAreStillRefused(): void
    {
        $this->write([$this->entry(['credential-headers' => ['Authorization']])]);
        $p = $this->auth('Bearer ' . $this->key());
        $this->assertStatus(403, static fn () => $p->assertCredentialsAllowed(Credentials::fromArray(['headers' => ['Authorization' => 'Bearer t']])));
    }

    public function testInvalidCredentialPolicyFailsClosed(): void
    {
        foreach ([
            ['allow-credentials' => 'yes'],
            ['credential-headers' => 'Authorization'],
            ['credential-headers' => ['Bad Name']],
            ['credential-headers' => ['Host']],
            ['credential-headers' => ['Proxy-Authorization']],
            ['credential-cookies' => [['ci_session']]],
            ['credential-cookies' => ['a;b']],
        ] as $over) {
            $this->write([$this->entry($over)]);
            $this->assertStatus(500, fn () => $this->auth('Bearer ' . $this->key()));
        }
    }

    public function testMissingPepperFailsClosed(): void
    {
        $this->assertStatus(500, fn () => $this->auth('Bearer ' . $this->key(), ''));
    }
}
