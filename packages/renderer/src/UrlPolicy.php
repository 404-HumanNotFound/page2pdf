<?php

declare(strict_types=1);

namespace Page2Pdf\Renderer;

use Closure;
use Page2Pdf\Renderer\Exception\ConfigurationException;
use Page2Pdf\Renderer\Exception\UrlNotAllowedException;

/**
 * Decides whether a URL may be rendered.
 *
 * 1. The URL is validated and normalised: https only, lowercase host, no
 *    user name or password, port 443 (dropped from the result).
 * 2. It must match at least one allow-list pattern. An empty list allows no URL.
 *    Patterns are PCRE bodies without delimiters, compiled with the D modifier
 *    so that $ matches only at the very end.
 * 3. The host must not be, or resolve to, a loopback, link-local, unspecified
 *    or cloud-metadata address (optionally also private ranges).
 *
 * Limits: Gotenberg resolves the host again when it loads the page, and the
 * page may redirect or load other resources. Those need renderer or network
 * controls; this class cannot see them.
 */
final class UrlPolicy
{
    /** @var list<string> compiled patterns */
    private array $patterns = [];

    /** @var Closure(string): list<string> */
    private Closure $resolver;

    /**
     * @param list<string>                     $allowedTargets
     * @param bool                             $blockPrivateNetworks also refuse RFC 1918 / ULA / CGNAT addresses
     * @param null|callable(string): list<string> $resolver host name → IP addresses (for tests or custom DNS)
     */
    public function __construct(
        array $allowedTargets,
        private readonly bool $blockPrivateNetworks = false,
        ?callable $resolver = null,
    ) {
        foreach ($allowedTargets as $i => $pattern) {
            if (! is_string($pattern) || $pattern === '') {
                throw new ConfigurationException("Allowed target #$i is not a non-empty string.");
            }
            $compiled = '~' . str_replace('~', '\\~', $pattern) . '~D';
            set_error_handler(static fn (): bool => true);
            try {
                $ok = preg_match($compiled, '');
            } finally {
                restore_error_handler();
            }
            if ($ok === false) {
                throw new ConfigurationException("Allowed target #$i is not a valid regular expression.");
            }
            $this->patterns[] = $compiled;
        }
        $this->resolver = $resolver !== null ? Closure::fromCallable($resolver) : self::systemResolver(...);
    }

    /**
     * Checks the URL and returns its normalised form, which is what must be
     * sent to the renderer.
     *
     * @throws UrlNotAllowedException
     */
    public function check(string $url): string
    {
        $normalised = self::normalise($url);

        if (! $this->matches($normalised)) {
            throw new UrlNotAllowedException("The URL's target is not in this API key's allowed targets.");
        }

        $host = (string) parse_url($normalised, PHP_URL_HOST);
        $this->assertPublicHost($host);

        return $normalised;
    }

    public function matches(string $normalisedUrl): bool
    {
        foreach ($this->patterns as $pattern) {
            if (preg_match($pattern, $normalisedUrl) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @throws UrlNotAllowedException
     */
    public static function normalise(string $url): string
    {
        if ($url === '' || strlen($url) > 8192 || preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            throw new UrlNotAllowedException('The URL is empty, too long or contains spaces or control characters.');
        }
        $parts = parse_url($url);
        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw new UrlNotAllowedException('The URL could not be parsed.');
        }
        if (strtolower($parts['scheme']) !== 'https') {
            throw new UrlNotAllowedException('Only https URLs can be rendered.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new UrlNotAllowedException('URLs with a user name or password are refused.');
        }
        if (isset($parts['port']) && $parts['port'] !== 443) {
            throw new UrlNotAllowedException('Only port 443 is allowed.');
        }

        $host = strtolower($parts['host']);
        if (preg_match('/[^\x21-\x7E]/', $host) === 1) {
            if (! function_exists('idn_to_ascii')) {
                throw new UrlNotAllowedException('Internationalised host names need the intl extension.');
            }
            $ascii = idn_to_ascii($host, IDNA_DEFAULT | IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
            if ($ascii === false) {
                throw new UrlNotAllowedException('The host name is invalid.');
            }
            $host = strtolower($ascii);
        }
        $host = rtrim($host, '.');
        $isIpv6 = str_starts_with($host, '[') && str_ends_with($host, ']');
        if (! $isIpv6 && preg_match('/^[a-z0-9.-]+$/D', $host) !== 1) {
            throw new UrlNotAllowedException('The host name is invalid.');
        }

        $path = $parts['path'] ?? '/';
        if ($path === '') {
            $path = '/';
        }

        return 'https://' . $host . $path
            . (isset($parts['query']) ? '?' . $parts['query'] : '')
            . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
    }

    /**
     * @throws UrlNotAllowedException
     */
    private function assertPublicHost(string $host): void
    {
        $literal = trim($host, '[]');
        if (filter_var($literal, FILTER_VALIDATE_IP) !== false) {
            $addresses = [$literal];
        } elseif (preg_match('/^[0-9.]+$/D', $host) === 1 || preg_match('/^0x/i', $host) === 1) {
            // Numeric forms such as 2130706433 or 0x7f.1 that browsers read as IPs.
            throw new UrlNotAllowedException('Numeric host names are refused.');
        } else {
            $addresses = ($this->resolver)($host);
            if ($addresses === []) {
                throw new UrlNotAllowedException('The host name could not be resolved.');
            }
        }

        foreach ($addresses as $ip) {
            if (self::isBlockedAddress($ip, $this->blockPrivateNetworks)) {
                throw new UrlNotAllowedException('The host resolves to a loopback, link-local, metadata or internal address.');
            }
        }
    }

    public static function isBlockedAddress(string $ip, bool $blockPrivate = false): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return true;
        }

        // IPv4-mapped / IPv4-compatible IPv6: check the embedded IPv4 address.
        if (strlen($bin) === 16) {
            if (str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff") || (str_starts_with($bin, str_repeat("\0", 12)) && substr($bin, 12) !== "\0\0\0\0" && substr($bin, 12) !== "\0\0\0\1")) {
                return self::isBlockedAddress((string) inet_ntop(substr($bin, 12)), $blockPrivate);
            }
        }

        $always = [
            '0.0.0.0/8', '127.0.0.0/8', '169.254.0.0/16', '100.100.100.200/32', '192.0.0.192/32',
            '224.0.0.0/4', '240.0.0.0/4', '255.255.255.255/32',
            '::/128', '::1/128', 'fe80::/10', 'fd00:ec2::254/128', 'ff00::/8', '64:ff9b::/96',
        ];
        $private = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10', 'fc00::/7', 'fec0::/10'];

        foreach ($blockPrivate ? [...$always, ...$private] : $always as $cidr) {
            if (self::inCidr($bin, $cidr)) {
                return true;
            }
        }

        return false;
    }

    private static function inCidr(string $bin, string $cidr): bool
    {
        [$net, $bits] = explode('/', $cidr);
        $netBin = (string) inet_pton($net);
        if (strlen($netBin) !== strlen($bin)) {
            return false;
        }
        $bits  = (int) $bits;
        $bytes = intdiv($bits, 8);
        if (substr($bin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($bin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask);
    }

    /**
     * The default resolver: A records via gethostbynamel(), AAAA via DNS.
     *
     * @return list<string>
     */
    public static function systemResolver(string $host): array
    {
        $ips = gethostbynamel($host) ?: [];
        $aaaa = @dns_get_record($host, DNS_AAAA) ?: [];
        foreach ($aaaa as $record) {
            if (isset($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($ips));
    }
}
