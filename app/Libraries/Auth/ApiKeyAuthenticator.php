<?php

declare(strict_types=1);

namespace App\Libraries\Auth;

use App\Libraries\Exceptions\ApiProblem;
use Page2Pdf\Renderer\Credentials;
use Page2Pdf\Renderer\Exception\ConfigurationException;
use Page2Pdf\Renderer\UrlPolicy;

/**
 * Authenticates "Authorization: Bearer p2p_<keyId>_<secret>" against the keys
 * in auth.json. The file stores only HMAC-SHA256(secret, PAGE2PDF_PEPPER) and is
 * read on every request, so removing or disabling a key takes effect at once.
 *
 * Fails closed: an unreadable file, invalid JSON, an invalid entry or an
 * invalid allowed-targets pattern rejects every request.
 */
final class ApiKeyAuthenticator implements Authenticator
{
    public const KEY_PATTERN   = '/^p2p_([A-Za-z0-9]{12})_([A-Za-z0-9_-]{43})$/D';
    public const DEFAULT_RATE  = 60;
    private const MAX_FILE_SIZE = 1_048_576;

    public function __construct(
        private readonly string $configPath,
        private readonly string $pepper,
    ) {
    }

    public function authenticate(?string $authorization): Principal
    {
        if ($this->pepper === '') {
            throw self::misconfigured('PAGE2PDF_PEPPER is not set.');
        }

        if ($authorization === null || preg_match('/^Bearer\s+(\S+)\s*$/Di', $authorization, $m) !== 1) {
            throw new ApiProblem(401, 'Unauthorized', 'Send the API key as "Authorization: Bearer <key>".', ['WWW-Authenticate' => 'Bearer']);
        }

        $keys = $this->loadKeys();

        if (preg_match(self::KEY_PATTERN, $m[1], $parts) !== 1) {
            throw self::unauthorized();
        }
        [, $keyId, $secret] = $parts;

        $hash  = hash_hmac('sha256', $secret, $this->pepper);
        $entry = $keys[$keyId] ?? null;

        if ($entry === null || ! hash_equals($entry['secretHash'], $hash) || ! $entry['enabled']) {
            throw self::unauthorized();
        }

        return new Principal(
            $keyId,
            $entry['name'],
            $entry['allowedTargets'],
            $entry['rateLimit'],
            $entry['allowCredentials'],
            $entry['credentialHeaders'],
            $entry['credentialCookies'],
        );
    }

    /**
     * @return array<string, array{name: string, secretHash: string, allowedTargets: list<string>, rateLimit: int, enabled: bool, allowCredentials: bool, credentialHeaders: list<string>, credentialCookies: list<string>}>
     */
    public function loadKeys(): array
    {
        $path = $this->configPath;
        if (! is_file($path) || ! is_readable($path)) {
            throw self::misconfigured('The API key file cannot be read.');
        }
        $size = filesize($path);
        if ($size === false || $size > self::MAX_FILE_SIZE) {
            throw self::misconfigured('The API key file is too large.');
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw self::misconfigured('The API key file cannot be read.');
        }

        try {
            $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw self::misconfigured('The API key file is not valid JSON.');
        }
        if (! is_array($data) || ! isset($data['keys']) || ! is_array($data['keys']) || ! array_is_list($data['keys'])) {
            throw self::misconfigured('The API key file must contain a "keys" list.');
        }

        $keys = [];
        foreach ($data['keys'] as $i => $entry) {
            if (! is_array($entry)) {
                throw self::misconfigured("Key entry #$i is not an object.");
            }
            $id = $entry['id'] ?? null;
            if (! is_string($id) || preg_match('/^[A-Za-z0-9]{12}$/D', $id) !== 1) {
                throw self::misconfigured("Key entry #$i has an invalid id (12 letters or digits).");
            }
            if (isset($keys[$id])) {
                throw self::misconfigured("Key id $id appears twice.");
            }
            $hash = $entry['secretHash'] ?? null;
            if (! is_string($hash) || preg_match('/^[0-9a-f]{64}$/D', $hash) !== 1) {
                throw self::misconfigured("Key $id has an invalid secretHash (64 lowercase hex characters).");
            }
            $targets = $entry['allowed-targets'] ?? [];
            if (! is_array($targets) || ! array_is_list($targets)) {
                throw self::misconfigured("Key $id: allowed-targets must be a list.");
            }
            try {
                new UrlPolicy($targets, false, static fn (): array => []);
            } catch (ConfigurationException $e) {
                throw self::misconfigured("Key $id: " . $e->getMessage());
            }
            $rate = $entry['rateLimit'] ?? self::DEFAULT_RATE;
            if (! is_int($rate) || $rate < 1) {
                throw self::misconfigured("Key $id: rateLimit must be a positive integer.");
            }
            $enabled = $entry['enabled'] ?? true;
            if (! is_bool($enabled)) {
                throw self::misconfigured("Key $id: enabled must be true or false.");
            }
            $name = $entry['name'] ?? $id;
            if (! is_string($name)) {
                throw self::misconfigured("Key $id: name must be a string.");
            }

            $allowCredentials = $entry['allow-credentials'] ?? false;
            if (! is_bool($allowCredentials)) {
                throw self::misconfigured("Key $id: allow-credentials must be true or false.");
            }
            $credentialHeaders = self::nameList($entry, 'credential-headers', $id, true);
            $credentialCookies = self::nameList($entry, 'credential-cookies', $id, false);

            $keys[$id] = [
                'name'              => $name,
                'secretHash'        => $hash,
                'allowedTargets'    => $targets,
                'rateLimit'         => $rate,
                'enabled'           => $enabled,
                'allowCredentials'  => $allowCredentials,
                'credentialHeaders' => $credentialHeaders,
                'credentialCookies' => $credentialCookies,
            ];
        }

        return $keys;
    }

    /**
     * A list of header or cookie names a key may forward. Fails closed on
     * anything that is not a list of HTTP tokens, or on a header that can
     * never be forwarded.
     *
     * @param array<string, mixed> $entry
     *
     * @return list<string>
     */
    private static function nameList(array $entry, string $field, string $id, bool $headers): array
    {
        $names = $entry[$field] ?? [];
        if (! is_array($names) || ! array_is_list($names)) {
            throw self::misconfigured("Key $id: $field must be a list.");
        }
        foreach ($names as $i => $name) {
            if (! is_string($name) || ! Credentials::isToken($name) || strlen($name) > Credentials::MAX_HEADER_NAME) {
                throw self::misconfigured("Key $id: $field #$i is not a valid name.");
            }
            if ($headers && Credentials::isRefusedHeader($name)) {
                throw self::misconfigured("Key $id: $field #$i names a header that can never be forwarded.");
            }
        }

        return $names;
    }

    private static function unauthorized(): ApiProblem
    {
        return new ApiProblem(401, 'Unauthorized', 'The API key is missing, unknown or disabled.', ['WWW-Authenticate' => 'Bearer']);
    }

    private static function misconfigured(string $reason): ApiProblem
    {
        log_message('critical', 'page2pdf auth configuration error: {reason}', ['reason' => $reason]);

        return new ApiProblem(500, 'Server misconfigured', 'The service cannot authenticate requests right now.');
    }
}
