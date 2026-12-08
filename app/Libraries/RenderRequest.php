<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Libraries\Exceptions\ApiProblem;
use Page2Pdf\Renderer\Credentials;
use Page2Pdf\Renderer\Exception\InvalidOptionsException;
use Page2Pdf\Renderer\Renderer;
use Page2Pdf\Renderer\RenderOptions;

/**
 * The validated body of POST /v1/render.
 */
final readonly class RenderRequest
{
    public const TYPE_HTML = 'html';
    public const TYPE_URL  = 'url';

    /**
     * @param array<string, string> $assets file name → raw bytes
     */
    private function __construct(
        public string $type,
        public RenderOptions $options,
        public ?string $html = null,
        public array $assets = [],
        public ?string $url = null,
        /** URL renders only; forwarded to the target origin alone. */
        public ?Credentials $credentials = null,
    ) {
    }

    /**
     * @throws ApiProblem 400
     */
    public static function fromJson(string $body): self
    {
        try {
            $data = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw self::bad('The body is not valid JSON.');
        }
        if (! is_array($data) || array_is_list($data)) {
            throw self::bad('The body must be a JSON object.');
        }
        self::onlyKeys($data, ['source', 'options'], 'body');

        $source = $data['source'] ?? null;
        if (! is_array($source) || array_is_list($source)) {
            throw self::bad('source must be an object.');
        }

        $options = $data['options'] ?? [];
        if (! is_array($options) || ($options !== [] && array_is_list($options))) {
            throw self::bad('options must be an object.');
        }
        try {
            $renderOptions = RenderOptions::fromArray($options);
        } catch (InvalidOptionsException $e) {
            throw self::bad($e->getMessage());
        }

        return match ($source['type'] ?? null) {
            self::TYPE_HTML => self::html($source, $renderOptions),
            self::TYPE_URL  => self::url($source, $renderOptions),
            default         => throw self::bad('source.type must be "html" or "url".'),
        };
    }

    /** @param array<string, mixed> $source */
    private static function html(array $source, RenderOptions $options): self
    {
        if (array_key_exists('credentials', $source)) {
            throw self::bad('credentials are only accepted for URL renders.');
        }
        self::onlyKeys($source, ['type', 'html', 'assets'], 'source');
        if (! isset($source['html']) || ! is_string($source['html']) || $source['html'] === '') {
            throw self::bad('source.html must be a non-empty string.');
        }

        $assets = [];
        $given  = $source['assets'] ?? [];
        if (! is_array($given) || ($given !== [] && array_is_list($given))) {
            throw self::bad('source.assets must be an object of file name to base64 content.');
        }
        if (count($given) > Renderer::MAX_ASSETS) {
            throw self::bad('At most ' . Renderer::MAX_ASSETS . ' assets are allowed.');
        }
        foreach ($given as $name => $b64) {
            $name = (string) $name;
            if (! Renderer::isAssetName($name)) {
                throw self::bad('Asset names must be 1 to 128 letters, digits, dots, dashes or underscores, start with a letter or digit, and not be index.html, header.html or footer.html.');
            }
            $bytes = is_string($b64) ? base64_decode($b64, true) : false;
            if ($bytes === false) {
                throw self::bad("Asset $name is not valid base64.");
            }
            $assets[$name] = $bytes;
        }

        return new self(self::TYPE_HTML, $options, html: $source['html'], assets: $assets);
    }

    /** @param array<string, mixed> $source */
    private static function url(array $source, RenderOptions $options): self
    {
        self::onlyKeys($source, ['type', 'url', 'credentials'], 'source');
        if (! isset($source['url']) || ! is_string($source['url']) || $source['url'] === '') {
            throw self::bad('source.url must be a non-empty string.');
        }

        $credentials = null;
        if (array_key_exists('credentials', $source)) {
            if (! is_array($source['credentials']) || ($source['credentials'] !== [] && array_is_list($source['credentials']))) {
                throw self::bad('source.credentials must be an object.');
            }
            try {
                $credentials = Credentials::fromArray($source['credentials']);
            } catch (InvalidOptionsException $e) {
                throw self::bad($e->getMessage());
            }
            if ($credentials->isEmpty()) {
                $credentials = null;
            }
        }

        return new self(self::TYPE_URL, $options, url: $source['url'], credentials: $credentials);
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string>         $allowed
     */
    private static function onlyKeys(array $data, array $allowed, string $where): void
    {
        $unknown = array_diff(array_map('strval', array_keys($data)), $allowed);
        if ($unknown !== []) {
            $key = substr(preg_replace('/[^A-Za-z0-9_.-]/', '?', (string) reset($unknown)) ?? '', 0, 40);

            throw self::bad("Unsupported field in $where: $key.");
        }
    }

    private static function bad(string $detail): ApiProblem
    {
        return new ApiProblem(400, 'Bad Request', $detail);
    }
}
