<?php

declare(strict_types=1);

namespace Page2Pdf\Client;

/**
 * Refuses, before sending, a render request that page2pdf's published rules (Capabilities)
 * say it would refuse. Each refusal carries the ErrorType page2pdf would have answered with,
 * names the field (and a header, cookie or asset name, which are not secret) and never quotes
 * a value. A rule page2pdf didn't publish, or published in a form this client doesn't know,
 * is not checked.
 */
final class RequestCheck
{
    public static function requestId(Capabilities $caps, string $requestId): void
    {
        $max = $caps->int('requestId.maxLength');
        if ($max !== null && strlen($requestId) > $max) {
            throw self::invalid("The request ID is longer than page2pdf's $max characters.");
        }
        $pattern = $caps->charset('requestId.charset');
        if ($pattern !== null && preg_match($pattern, $requestId) !== 1) {
            throw self::invalid('The request ID has characters page2pdf does not accept.');
        }
    }

    /**
     * @param array<string, mixed> $options the merged options that will be sent
     */
    public static function options(Capabilities $caps, array $options): void
    {
        foreach (['paper' => 'options.paper', 'orientation' => 'options.orientation'] as $key => $path) {
            $allowed = $caps->names($path);
            if ($allowed !== null && isset($options[$key]) && ! in_array($options[$key], $allowed, true)) {
                throw self::invalid("$key must be one of " . implode(', ', $allowed) . '.');
            }
        }

        if (isset($options['margins']) && is_array($options['margins'])) {
            $sides = $caps->names('options.marginSides');
            $units = $caps->names('options.marginUnits');
            foreach ($options['margins'] as $side => $value) {
                $side = (string) $side;
                if ($sides !== null && ! in_array($side, $sides, true)) {
                    throw self::invalid('margins accepts only ' . implode(', ', $sides) . '.');
                }
                if ($units !== null && (! is_string($value)
                    || preg_match('/^(?:0|\d{1,4}(?:\.\d{1,3})?([a-z]+))$/D', $value, $m) !== 1
                    || (isset($m[1]) && ! in_array($m[1], $units, true)))) {
                    throw self::invalid('margins.' . self::safe($side) . ' must be a length in ' . implode(', ', $units) . '.');
                }
            }
        }

        $keywords    = $caps->names('options.waitFor.keywords');
        $selectorMax = $caps->int('options.waitFor.selectorMaxLength');
        if (isset($options['waitFor']) && is_string($options['waitFor']) && $keywords !== null && $selectorMax !== null
            && ! in_array($options['waitFor'], $keywords, true)
            && ($options['waitFor'] === '' || strlen($options['waitFor']) > $selectorMax || preg_match('/[\x00-\x1F\x7F]/', $options['waitFor']) === 1)) {
            throw self::invalid('waitFor must be ' . implode(', ', $keywords) . " or a CSS selector of at most $selectorMax characters.");
        }

        $templateMax = $caps->int('options.templateMaxBytes');
        foreach (['headerHtml', 'footerHtml'] as $key) {
            if ($templateMax !== null && isset($options[$key]) && is_string($options[$key]) && strlen($options[$key]) > $templateMax) {
                throw self::invalid("$key is larger than page2pdf's $templateMax bytes.");
            }
        }

        if (isset($options['filename']) && is_string($options['filename'])) {
            $name = $options['filename'];
            $min  = $caps->int('options.filename.minLength');
            $max  = $caps->int('options.filename.maxLength');
            $ext  = $caps->get('options.filename.extension');
            if (($min !== null && strlen($name) < $min) || ($max !== null && strlen($name) > $max)
                || (is_string($ext) && ! str_ends_with(strtolower($name), strtolower($ext)))) {
                throw self::invalid('filename must be ' . ($min ?? 1) . ' to ' . ($max ?? '…') . ' characters' . (is_string($ext) ? " ending in $ext" : '') . '.');
            }
        }
    }

    /**
     * @param array<string, string> $assets file name => raw bytes
     */
    public static function assets(Capabilities $caps, array $assets): void
    {
        $max = $caps->int('assets.max');
        if ($max !== null && count($assets) > $max) {
            throw self::invalid("At most $max assets are allowed.");
        }

        $nameMax  = $caps->int('assets.nameMaxLength');
        $charset  = $caps->charset('assets.nameCharset');
        $first    = $caps->charset('assets.nameFirst');
        $reserved = array_map('strtolower', $caps->names('assets.reservedNames') ?? []);
        foreach (array_keys($assets) as $name) {
            $name = (string) $name;
            if ($name === '' || ($nameMax !== null && strlen($name) > $nameMax)
                || ($charset !== null && preg_match($charset, $name) !== 1)
                || ($first !== null && preg_match($first, $name[0]) !== 1)
                || in_array(strtolower($name), $reserved, true)) {
                throw self::invalid('Asset name "' . self::safe($name) . '" is not one page2pdf accepts.');
            }
        }
    }

    /**
     * @param array{headers?: array<string, string>, cookies?: list<array{name: string, value: string, path?: string}>} $credentials
     *                                                                                                                  already shape-checked
     */
    public static function credentials(Capabilities $caps, #[\SensitiveParameter] array $credentials): void
    {
        $headers = $credentials['headers'] ?? [];
        $cookies = $credentials['cookies'] ?? [];
        if ($headers === [] && $cookies === []) {
            return;
        }

        if ($caps->get('key.allowCredentials') === false) {
            throw new Page2PdfException('Refused before sending: this API key may not forward credentials.', type: ErrorType::TargetNotAllowed);
        }

        $nameMax  = $caps->int('credentials.maxNameLength');
        $nameRule = $caps->charset('credentials.nameCharset');

        $max = $caps->int('credentials.maxHeaders');
        if ($max !== null && count($headers) > $max) {
            throw self::invalid("At most $max credential headers are allowed.");
        }
        $refused    = array_map('strtolower', $caps->names('credentials.refusedHeaders') ?? []);
        $prefixes   = array_map('strtolower', $caps->names('credentials.refusedHeaderPrefixes') ?? []);
        $valueMax   = $caps->int('credentials.maxHeaderValueBytes');
        $keyHeaders = $caps->names('key.credentialHeaders');
        foreach ($headers as $name => $value) {
            $name  = (string) $name;
            $lower = strtolower($name);
            self::checkName($name, $nameMax, $nameRule, 'header');
            if (in_array($lower, $refused, true) || array_filter($prefixes, static fn (string $p): bool => str_starts_with($lower, $p)) !== []) {
                throw self::invalid('The ' . self::safe($name) . ' header cannot be forwarded.');
            }
            if ($valueMax !== null && strlen($value) > $valueMax) {
                throw self::invalid('The ' . self::safe($name) . " header is longer than page2pdf's $valueMax bytes.");
            }
            if ($keyHeaders !== null && ! in_array($lower, array_map('strtolower', $keyHeaders), true)) {
                throw self::invalid('This API key may not forward the ' . self::safe($name) . ' header.');
            }
        }

        $max = $caps->int('credentials.maxCookies');
        if ($max !== null && count($cookies) > $max) {
            throw self::invalid("At most $max credential cookies are allowed.");
        }
        $valueMax   = $caps->int('credentials.maxCookieValueBytes');
        $valueRule  = $caps->charset('credentials.cookieValueCharset');
        $pathMax    = $caps->int('credentials.maxCookiePathLength');
        $keyCookies = $caps->names('key.credentialCookies');
        foreach ($cookies as $cookie) {
            $name = $cookie['name'];
            self::checkName($name, $nameMax, $nameRule, 'cookie');
            $value = $cookie['value'];
            if (($valueMax !== null && strlen($value) > $valueMax) || ($valueRule !== null && $value !== '' && preg_match($valueRule, $value) !== 1)) {
                throw self::invalid('The ' . self::safe($name) . ' cookie value must be at most ' . ($valueMax ?? '…') . ' bytes of cookie-safe characters.');
            }
            if ($pathMax !== null && isset($cookie['path']) && strlen($cookie['path']) > $pathMax) {
                throw self::invalid('The ' . self::safe($name) . " cookie path is longer than $pathMax characters.");
            }
            if ($keyCookies !== null && ! in_array($name, $keyCookies, true)) {
                throw self::invalid('This API key may not forward the ' . self::safe($name) . ' cookie.');
            }
        }
    }

    public static function bodySize(Capabilities $caps, int $bytes): void
    {
        $max = $caps->int('request.maxBodyBytes');
        if ($max !== null && $bytes > $max) {
            throw new Page2PdfException("Refused before sending: the request is $bytes bytes, over page2pdf's limit of $max.", type: ErrorType::RequestTooLarge);
        }
    }

    private static function checkName(string $name, ?int $max, ?string $rule, string $what): void
    {
        if ($name === '' || ($max !== null && strlen($name) > $max) || ($rule !== null && preg_match($rule, $name) !== 1)) {
            throw self::invalid("Credential $what names must be HTTP tokens" . ($max !== null ? " of at most $max characters" : '') . '.');
        }
    }

    private static function invalid(string $message): Page2PdfException
    {
        return new Page2PdfException('Refused before sending: ' . $message, type: ErrorType::InvalidRequest);
    }

    /** A name fit for a message: printable ASCII only, at most 64 characters. */
    private static function safe(string $name): string
    {
        return substr((string) preg_replace('/[^\x21-\x7E]/', '?', $name), 0, 64);
    }
}
