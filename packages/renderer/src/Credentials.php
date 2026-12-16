<?php

declare(strict_types=1);

namespace Page2Pdf\Renderer;

use Page2Pdf\Renderer\Exception\InvalidOptionsException;

/**
 * Credentials a URL render forwards to the target page: HTTP headers and
 * cookies, opaque to page2pdf (a bearer token, a basic-auth header, a session
 * cookie, a one-time print token…).
 *
 * The Renderer sends them only to the target URL's origin: headers carry a
 * Gotenberg scope, cookies are host-only, Secure and HttpOnly. Other hosts
 * the page loads from, and redirect targets, never see them.
 *
 * Values never appear in messages, dumps or logs: errors name the field only,
 * and __debugInfo() shows names.
 */
final class Credentials
{
    public const MAX_HEADERS       = 10;
    public const MAX_COOKIES       = 10;
    public const MAX_HEADER_NAME   = 64;
    public const MAX_HEADER_VALUE  = 8192;
    public const MAX_COOKIE_VALUE  = 4096;
    public const MAX_COOKIE_PATH   = 256;

    /** Published names for the character rules below (GET /v1/capabilities). */
    public const NAME_CHARSET         = 'rfc9110-token';
    public const COOKIE_VALUE_CHARSET = 'rfc6265-cookie-octet';

    /** RFC 6265 cookie-octet: no controls, spaces, quotes, commas, semicolons or backslashes. */
    private const COOKIE_VALUE_PATTERN = '/^[\x21\x23-\x2B\x2D-\x3A\x3C-\x5B\x5D-\x7E]*$/D';

    /** Header names a caller may never forward (lowercase). */
    public const REFUSED_HEADERS = [
        'host', 'cookie', 'content-length', 'content-type', 'transfer-encoding', 'connection',
        'keep-alive', 'upgrade', 'te', 'trailer', 'expect', 'origin', 'referer',
    ];

    /** Prefixes of header names a caller may never forward (lowercase). */
    public const REFUSED_PREFIXES = ['proxy-', 'sec-'];

    /**
     * @param array<string, string>                                   $headers name → value
     * @param list<array{name: string, value: string, path: string}>  $cookies
     */
    private function __construct(
        #[\SensitiveParameter] private readonly array $headers,
        #[\SensitiveParameter] private readonly array $cookies,
    ) {
    }

    public static function none(): self
    {
        return new self([], []);
    }

    /**
     * Builds credentials from decoded JSON: {"headers": {name: value}, "cookies": [{name, value, path?}]}.
     *
     * @param array<string, mixed> $input
     *
     * @throws InvalidOptionsException naming the offending field, never its value
     */
    public static function fromArray(#[\SensitiveParameter] array $input): self
    {
        $unknown = array_diff(array_map('strval', array_keys($input)), ['headers', 'cookies']);
        if ($unknown !== []) {
            throw new InvalidOptionsException('Unsupported field in credentials: ' . self::safe((string) reset($unknown)) . '.');
        }

        $headers = [];
        $given   = $input['headers'] ?? [];
        if (! is_array($given) || ($given !== [] && array_is_list($given))) {
            throw new InvalidOptionsException('credentials.headers must be an object of header name to value.');
        }
        if (count($given) > self::MAX_HEADERS) {
            throw new InvalidOptionsException('At most ' . self::MAX_HEADERS . ' credential headers are allowed.');
        }
        $seen = [];
        foreach ($given as $name => $value) {
            $name = (string) $name;
            if (! self::isToken($name) || strlen($name) > self::MAX_HEADER_NAME) {
                throw new InvalidOptionsException('Credential header names must be HTTP tokens of at most ' . self::MAX_HEADER_NAME . ' characters.');
            }
            if (self::isRefusedHeader($name)) {
                throw new InvalidOptionsException("The $name header cannot be forwarded.");
            }
            $lower = strtolower($name);
            if (isset($seen[$lower])) {
                throw new InvalidOptionsException("The $name header appears twice.");
            }
            $seen[$lower] = true;
            if (! is_string($value) || $value === '' || strlen($value) > self::MAX_HEADER_VALUE) {
                throw new InvalidOptionsException("The $name header must be a non-empty string of at most " . self::MAX_HEADER_VALUE . ' bytes.');
            }
            if (preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value) === 1) {
                throw new InvalidOptionsException("The $name header contains control characters.");
            }
            // Gotenberg reads ";scope=<regex>" from the value; only page2pdf sets it.
            if (preg_match('/;\s*scope\s*=/i', $value) === 1) {
                throw new InvalidOptionsException("The $name header must not contain a scope.");
            }
            $headers[$name] = $value;
        }

        $cookies = [];
        $given   = $input['cookies'] ?? [];
        if (! is_array($given) || ! array_is_list($given)) {
            throw new InvalidOptionsException('credentials.cookies must be a list of {name, value, path?} objects.');
        }
        if (count($given) > self::MAX_COOKIES) {
            throw new InvalidOptionsException('At most ' . self::MAX_COOKIES . ' credential cookies are allowed.');
        }
        $seen = [];
        foreach ($given as $i => $cookie) {
            if (! is_array($cookie) || (array_is_list($cookie) && $cookie !== [])) {
                throw new InvalidOptionsException("credentials.cookies[$i] must be an object.");
            }
            $extra = array_diff(array_map('strval', array_keys($cookie)), ['name', 'value', 'path']);
            if ($extra !== []) {
                throw new InvalidOptionsException("Unsupported field in credentials.cookies[$i]: " . self::safe((string) reset($extra)) . '.');
            }
            $name = $cookie['name'] ?? null;
            if (! is_string($name) || ! self::isToken($name) || strlen($name) > self::MAX_HEADER_NAME) {
                throw new InvalidOptionsException("credentials.cookies[$i].name must be a token of at most " . self::MAX_HEADER_NAME . ' characters.');
            }
            $value = $cookie['value'] ?? null;
            if (! is_string($value) || strlen($value) > self::MAX_COOKIE_VALUE || preg_match(self::COOKIE_VALUE_PATTERN, $value) !== 1) {
                throw new InvalidOptionsException("The $name cookie value must be at most " . self::MAX_COOKIE_VALUE . ' bytes of cookie-safe characters.');
            }
            $path = $cookie['path'] ?? '/';
            if (! is_string($path) || ! str_starts_with($path, '/') || strlen($path) > self::MAX_COOKIE_PATH || preg_match('/[\x00-\x20\x7F;]/', $path) === 1) {
                throw new InvalidOptionsException("The $name cookie path must start with / and be at most " . self::MAX_COOKIE_PATH . ' characters without spaces or semicolons.');
            }
            if (isset($seen[$name . "\0" . $path])) {
                throw new InvalidOptionsException("The $name cookie appears twice for the same path.");
            }
            $seen[$name . "\0" . $path] = true;
            $cookies[] = ['name' => $name, 'value' => $value, 'path' => $path];
        }

        return new self($headers, $cookies);
    }

    public function isEmpty(): bool
    {
        return $this->headers === [] && $this->cookies === [];
    }

    /** @return array<string, string> name → value */
    public function headers(): array
    {
        return $this->headers;
    }

    /** @return list<array{name: string, value: string, path: string}> */
    public function cookies(): array
    {
        return $this->cookies;
    }

    /** @return list<string> */
    public function headerNames(): array
    {
        return array_keys($this->headers);
    }

    /** @return list<string> */
    public function cookieNames(): array
    {
        return array_values(array_unique(array_column($this->cookies, 'name')));
    }

    /**
     * Every value, for scrubbing them out of messages.
     *
     * @return list<string>
     */
    public function secrets(): array
    {
        return array_values(array_filter(
            [...array_values($this->headers), ...array_column($this->cookies, 'value')],
            static fn (string $v): bool => $v !== '',
        ));
    }

    /** Short summary for logs: counts only. */
    public function summary(): string
    {
        return 'h' . count($this->headers) . 'c' . count($this->cookies);
    }

    /** Replaces every credential value in $message. */
    public function scrub(string $message): string
    {
        $secrets = $this->secrets();
        usort($secrets, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($secrets as $secret) {
            $message = str_replace($secret, '[credential]', $message);
        }

        return $message;
    }

    public static function isToken(string $name): bool
    {
        return preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/D', $name) === 1;
    }

    public static function isRefusedHeader(string $name): bool
    {
        $lower = strtolower($name);
        if (in_array($lower, self::REFUSED_HEADERS, true)) {
            return true;
        }
        foreach (self::REFUSED_PREFIXES as $prefix) {
            if (str_starts_with($lower, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{headers: list<string>, cookies: list<string>} */
    public function __debugInfo(): array
    {
        return ['headers' => $this->headerNames(), 'cookies' => $this->cookieNames()];
    }

    public function __serialize(): array
    {
        throw new \LogicException('Credentials cannot be serialised.');
    }

    private static function safe(string $key): string
    {
        return substr(preg_replace('/[^A-Za-z0-9_.-]/', '?', $key) ?? '', 0, 40);
    }
}
