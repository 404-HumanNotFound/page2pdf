<?php

declare(strict_types=1);

namespace Page2Pdf\Client;

/**
 * page2pdf's published rules (GET /v1/capabilities), used by the client to refuse a request
 * page2pdf would refuse, before sending it, and to choose its timeout.
 *
 * Advisory and tighten-only:
 *   - every field is validated (type, range, list shape) and anything invalid or unknown is
 *     dropped, so that check is skipped and page2pdf decides as it would anyway;
 *   - character rules arrive as names ('alnum._-', 'rfc9110-token', ...) and are mapped to the
 *     client's own patterns (CHARSETS); a pattern is never taken from the server, and an
 *     unknown name means no check;
 *   - these checks are added to the client's own, never in place of them.
 */
final class Capabilities
{
    /** Document versions this client understands. */
    public const SUPPORTED_VERSIONS = [1];

    /** Character rules by published name. Anchored; '+' because emptiness is checked separately. */
    public const CHARSETS = [
        'alnum._:-'            => '/^[A-Za-z0-9._:-]+$/D',
        'alnum._-'             => '/^[A-Za-z0-9._-]+$/D',
        'alnum'                => '/^[A-Za-z0-9]+$/D',
        'rfc9110-token'        => '/^[!#$%&\'*+.^_`|~0-9A-Za-z-]+$/D',
        'rfc6265-cookie-octet' => '/^[\x21\x23-\x2B\x2D-\x3A\x3C-\x5B\x5D-\x7E]+$/D',
    ];

    /**
     * Accepted fields: path => [type, min, max]. Types: int, bool, string (single line, at most
     * max characters), names (list of single-line strings, at most max items).
     */
    private const SCHEMA = [
        'requestId.maxLength'                => ['int', 1, 4096],
        'requestId.charset'                  => ['string', 1, 64],
        'request.maxBodyBytes'               => ['int', 1, 17_179_869_184],
        'options.keys'                       => ['names', 0, 64],
        'options.paper'                      => ['names', 0, 64],
        'options.orientation'                => ['names', 0, 16],
        'options.marginSides'                => ['names', 0, 16],
        'options.marginUnits'                => ['names', 0, 32],
        'options.waitFor.keywords'           => ['names', 0, 16],
        'options.waitFor.selectorMaxLength'  => ['int', 1, 1_048_576],
        'options.templateMaxBytes'           => ['int', 1, 1_073_741_824],
        'options.filename.minLength'         => ['int', 1, 4096],
        'options.filename.maxLength'         => ['int', 1, 4096],
        'options.filename.extension'         => ['string', 1, 16],
        'assets.max'                         => ['int', 0, 1_000_000],
        'assets.nameMaxLength'               => ['int', 1, 4096],
        'assets.nameCharset'                 => ['string', 1, 64],
        'assets.nameFirst'                   => ['string', 1, 64],
        'assets.reservedNames'               => ['names', 0, 256],
        'credentials.maxHeaders'             => ['int', 0, 1000],
        'credentials.maxCookies'             => ['int', 0, 1000],
        'credentials.maxNameLength'          => ['int', 1, 4096],
        'credentials.nameCharset'            => ['string', 1, 64],
        'credentials.maxHeaderValueBytes'    => ['int', 1, 1_048_576],
        'credentials.maxCookieValueBytes'    => ['int', 1, 1_048_576],
        'credentials.maxCookiePathLength'    => ['int', 1, 65_536],
        'credentials.refusedHeaders'         => ['names', 0, 256],
        'credentials.refusedHeaderPrefixes'  => ['names', 0, 64],
        'credentials.cookieValueCharset'     => ['string', 1, 64],
        'timeouts.renderSeconds'             => ['int', 1, 86_400],
        'timeouts.queueWaitSeconds'          => ['int', 0, 86_400],
        'timeouts.suggestedClientSeconds'    => ['int', 1, 86_400],
        'key.id'                             => ['string', 1, 64],
        'key.name'                           => ['string', 1, 256],
        'key.rateLimitPerMinute'             => ['int', 0, 1_000_000],
        'key.allowCredentials'               => ['bool', 0, 0],
        'key.credentialHeaders'              => ['names', 0, 256],
        'key.credentialCookies'              => ['names', 0, 256],
    ];

    /**
     * @param array<string, mixed> $values validated values by SCHEMA path
     */
    private function __construct(public readonly int $version, private readonly array $values)
    {
    }

    /**
     * @param array<string, mixed> $document the decoded JSON
     *
     * @throws Page2PdfException ErrorType::UnexpectedResponse for a version this client doesn't support
     */
    public static function fromArray(array $document): self
    {
        $version = $document['version'] ?? null;
        if (! is_int($version) || ! in_array($version, self::SUPPORTED_VERSIONS, true)) {
            throw new Page2PdfException(
                'page2pdf capabilities version ' . (is_int($version) ? $version : '?') . ' is not supported by this client.',
                type: ErrorType::UnexpectedResponse,
            );
        }

        $values = [];
        foreach (self::SCHEMA as $path => [$type, $min, $max]) {
            $value = self::at($document, $path);
            $value = match ($type) {
                'int'    => is_int($value) && $value >= $min && $value <= $max ? $value : null,
                'bool'   => is_bool($value) ? $value : null,
                'string' => self::line($value, $max),
                'names'  => self::nameList($value, $max),
            };
            if ($value !== null) {
                $values[$path] = $value;
            }
        }

        return new self($version, $values);
    }

    /**
     * The validated document, for caching; fromArray() takes it back.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $out = ['version' => $this->version];
        foreach ($this->values as $path => $value) {
            $ref = &$out;
            foreach (explode('.', $path) as $part) {
                $ref = &$ref[$part];
            }
            $ref = $value;
            unset($ref);
        }

        return $out;
    }

    /** A published value by path (e.g. 'credentials.maxHeaders'), or null when unknown. */
    public function get(string $path): mixed
    {
        return $this->values[$path] ?? null;
    }

    public function int(string $path): ?int
    {
        $value = $this->get($path);

        return is_int($value) ? $value : null;
    }

    /** @return list<string>|null */
    public function names(string $path): ?array
    {
        $value = $this->get($path);

        return is_array($value) ? $value : null;
    }

    /** The client's pattern for the charset published at $path, or null when unknown. */
    public function charset(string $path): ?string
    {
        $name = $this->get($path);

        return is_string($name) ? (self::CHARSETS[$name] ?? null) : null;
    }

    /** Seconds page2pdf suggests a client waits for a render, if it said. */
    public function suggestedTimeout(): ?int
    {
        return $this->int('timeouts.suggestedClientSeconds');
    }

    private static function at(array $document, string $path): mixed
    {
        $value = $document;
        foreach (explode('.', $path) as $part) {
            if (! is_array($value) || ! array_key_exists($part, $value)) {
                return null;
            }
            $value = $value[$part];
        }

        return $value;
    }

    private static function line(mixed $value, int $max): ?string
    {
        return is_string($value) && $value !== '' && strlen($value) <= $max && preg_match('/[\x00-\x1F\x7F]/', $value) === 0
            ? $value
            : null;
    }

    /** @return list<string>|null */
    private static function nameList(mixed $value, int $max): ?array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) > $max) {
            return null;
        }
        foreach ($value as $name) {
            if (self::line($name, 256) === null) {
                return null;
            }
        }

        return $value;
    }
}
