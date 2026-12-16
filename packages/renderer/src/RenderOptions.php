<?php

declare(strict_types=1);

namespace Page2Pdf\Renderer;

use Page2Pdf\Renderer\Exception\InvalidOptionsException;

/**
 * The render options the package supports. Only these are ever forwarded to
 * Gotenberg; anything else a caller sends is refused, never passed through.
 */
final readonly class RenderOptions
{
    public const PAPER_SIZES   = ['A4', 'A3', 'Letter', 'Legal'];
    public const ORIENTATIONS  = ['portrait', 'landscape'];
    public const WAIT_LOAD     = 'load';
    public const WAIT_IDLE     = 'networkidle';
    public const DEFAULT_MARGINS = ['top' => '50mm', 'bottom' => '20mm', 'left' => '10mm', 'right' => '10mm'];
    public const MAX_TEMPLATE_BYTES = 1_048_576;

    public const MARGIN_SIDES = ['top', 'bottom', 'left', 'right'];
    public const MARGIN_UNITS = ['mm', 'cm', 'in', 'px', 'pt', 'pc'];
    public const MAX_SELECTOR_LENGTH = 256;
    public const FILENAME_MIN = 5;
    public const FILENAME_MAX = 200;

    public const KNOWN_KEYS = [
        'paper', 'orientation', 'margins', 'headerHtml', 'footerHtml', 'printBackground', 'waitFor', 'filename',
    ];

    /**
     * @param array{top: string, bottom: string, left: string, right: string} $margins
     */
    public function __construct(
        public string $paper = 'A4',
        public string $orientation = 'portrait',
        public array $margins = self::DEFAULT_MARGINS,
        public ?string $headerHtml = null,
        public ?string $footerHtml = null,
        public bool $printBackground = true,
        public string $waitFor = self::WAIT_LOAD,
        public string $filename = 'document.pdf',
    ) {
        if (! in_array($paper, self::PAPER_SIZES, true)) {
            throw new InvalidOptionsException('paper must be one of ' . implode(', ', self::PAPER_SIZES) . '.');
        }
        if (! in_array($orientation, self::ORIENTATIONS, true)) {
            throw new InvalidOptionsException('orientation must be portrait or landscape.');
        }
        foreach (['top', 'bottom', 'left', 'right'] as $side) {
            if (! isset($margins[$side]) || ! self::isCssLength($margins[$side])) {
                throw new InvalidOptionsException("margins.$side must be a CSS length such as 10mm, 1in or 20px.");
            }
        }
        if (array_diff(array_keys($margins), ['top', 'bottom', 'left', 'right']) !== []) {
            throw new InvalidOptionsException('margins accepts only top, bottom, left and right.');
        }
        foreach (['headerHtml' => $headerHtml, 'footerHtml' => $footerHtml] as $name => $tpl) {
            if ($tpl !== null && strlen($tpl) > self::MAX_TEMPLATE_BYTES) {
                throw new InvalidOptionsException("$name is larger than 1 MB.");
            }
        }
        if ($waitFor !== self::WAIT_LOAD && $waitFor !== self::WAIT_IDLE && ! self::isSelector($waitFor)) {
            throw new InvalidOptionsException('waitFor must be load, networkidle or a CSS selector of at most 256 characters.');
        }
        if (! self::isFilename($filename)) {
            throw new InvalidOptionsException('filename must be 1 to 200 characters, end in .pdf, and contain no path separators or control characters.');
        }
    }

    /**
     * Builds options from decoded JSON, applying the defaults. Unknown keys and
     * wrong types are refused.
     *
     * @param array<string, mixed> $input
     */
    public static function fromArray(array $input): self
    {
        $unknown = array_diff(array_keys($input), self::KNOWN_KEYS);
        if ($unknown !== []) {
            throw new InvalidOptionsException('Unsupported option: ' . self::safeKey((string) reset($unknown)) . '.');
        }

        $margins = self::DEFAULT_MARGINS;
        if (array_key_exists('margins', $input)) {
            if (! is_array($input['margins']) || ($input['margins'] !== [] && array_is_list($input['margins']))) {
                throw new InvalidOptionsException('margins must be an object.');
            }
            foreach ($input['margins'] as $side => $value) {
                if (! is_string($value)) {
                    throw new InvalidOptionsException('margins.' . self::safeKey((string) $side) . ' must be a string.');
                }
                $margins[$side] = $value;
            }
        }

        return new self(
            paper: self::string($input, 'paper') ?? 'A4',
            orientation: self::string($input, 'orientation') ?? 'portrait',
            margins: $margins,
            headerHtml: self::string($input, 'headerHtml'),
            footerHtml: self::string($input, 'footerHtml'),
            printBackground: self::bool($input, 'printBackground') ?? true,
            waitFor: self::string($input, 'waitFor') ?? self::WAIT_LOAD,
            filename: self::string($input, 'filename') ?? 'document.pdf',
        );
    }

    public function isLandscape(): bool
    {
        return $this->orientation === 'landscape';
    }

    public function waitsForSelector(): bool
    {
        return $this->waitFor !== self::WAIT_LOAD && $this->waitFor !== self::WAIT_IDLE;
    }

    public static function isCssLength(mixed $value): bool
    {
        return is_string($value) && preg_match('/^(?:0|\d{1,4}(?:\.\d{1,3})?(?:' . implode('|', self::MARGIN_UNITS) . '))$/D', $value) === 1;
    }

    private static function isSelector(string $value): bool
    {
        return $value !== '' && strlen($value) <= self::MAX_SELECTOR_LENGTH && preg_match('/[\x00-\x1F\x7F]/', $value) === 0;
    }

    private static function isFilename(string $value): bool
    {
        return strlen($value) >= self::FILENAME_MIN
            && strlen($value) <= self::FILENAME_MAX
            && mb_check_encoding($value, 'UTF-8')
            && preg_match('/[\x00-\x1F\x7F\/\\\\"]/', $value) === 0
            && str_ends_with(strtolower($value), '.pdf')
            && $value[0] !== '.';
    }

    /** @param array<string, mixed> $input */
    private static function string(array $input, string $key): ?string
    {
        if (! array_key_exists($key, $input) || $input[$key] === null) {
            return null;
        }
        if (! is_string($input[$key])) {
            throw new InvalidOptionsException("$key must be a string.");
        }

        return $input[$key];
    }

    /** @param array<string, mixed> $input */
    private static function bool(array $input, string $key): ?bool
    {
        if (! array_key_exists($key, $input) || $input[$key] === null) {
            return null;
        }
        if (! is_bool($input[$key])) {
            throw new InvalidOptionsException("$key must be true or false.");
        }

        return $input[$key];
    }

    private static function safeKey(string $key): string
    {
        return substr(preg_replace('/[^A-Za-z0-9_.-]/', '?', $key) ?? '', 0, 40);
    }
}
