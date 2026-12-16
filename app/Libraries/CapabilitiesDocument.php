<?php

declare(strict_types=1);

namespace App\Libraries;

use App\Libraries\Auth\Principal;
use Config\Page2Pdf;
use Page2Pdf\Renderer\Credentials;
use Page2Pdf\Renderer\Renderer;
use Page2Pdf\Renderer\RenderOptions;

/**
 * The body of GET /v1/capabilities: the rules a render request must meet, so a client can
 * refuse a bad request before sending it and pick its timeout.
 *
 * Every value comes from the constant or setting that enforces it, never a copy. What is
 * published, and why it is safe:
 *   - protocol rules (request ID, options, assets, credentials): already public in the README
 *     and in 400 messages;
 *   - the request size and render/queue timeouts: a key holder can find them by probing, and
 *     a client needs them;
 *   - the calling key's own rate limit and credential allow-list, never another key's.
 * Never published: allowed-targets (a leaked key would map internal hosts), secret hashes,
 * the pepper, the auth file path, the renderer's address or credentials, maxConcurrency
 * (capacity), requireHttps, blockPrivateNetworks and the dev host map.
 *
 * Character rules are published as names ('alnum._:-', 'rfc9110-token', ...), never as
 * patterns, so clients map names they know to their own checks and never run ours.
 */
final class CapabilitiesDocument
{
    public const VERSION = 1;

    /** Seconds added to queue wait + render timeout for the suggested client timeout. */
    private const TRANSFER_ALLOWANCE = 5;

    /**
     * @return array<string, mixed>
     */
    public static function build(Principal $principal, Page2Pdf $config): array
    {
        $defaults = new RenderOptions();

        return [
            'version'   => self::VERSION,
            'requestId' => ['maxLength' => RequestId::MAX_LENGTH, 'charset' => RequestId::CHARSET],
            'request'   => ['maxBodyBytes' => $config->maxBodyBytes()],
            'options'   => [
                'keys'             => RenderOptions::KNOWN_KEYS,
                'paper'            => RenderOptions::PAPER_SIZES,
                'orientation'      => RenderOptions::ORIENTATIONS,
                'marginSides'      => RenderOptions::MARGIN_SIDES,
                'marginUnits'      => RenderOptions::MARGIN_UNITS,
                'waitFor'          => [
                    'keywords'          => [RenderOptions::WAIT_LOAD, RenderOptions::WAIT_IDLE],
                    'selectorMaxLength' => RenderOptions::MAX_SELECTOR_LENGTH,
                ],
                'templateMaxBytes' => RenderOptions::MAX_TEMPLATE_BYTES,
                'filename'         => [
                    'minLength' => RenderOptions::FILENAME_MIN,
                    'maxLength' => RenderOptions::FILENAME_MAX,
                    'extension' => '.pdf',
                ],
                'defaults' => [
                    'paper'           => $defaults->paper,
                    'orientation'     => $defaults->orientation,
                    'margins'         => $defaults->margins,
                    'printBackground' => $defaults->printBackground,
                    'waitFor'         => $defaults->waitFor,
                    'filename'        => $defaults->filename,
                ],
            ],
            'assets' => [
                'max'           => Renderer::MAX_ASSETS,
                'nameMaxLength' => Renderer::ASSET_NAME_MAX,
                'nameCharset'   => 'alnum._-',
                'nameFirst'     => 'alnum',
                'reservedNames' => Renderer::RESERVED_NAMES,
            ],
            'credentials' => [
                'maxHeaders'            => Credentials::MAX_HEADERS,
                'maxCookies'            => Credentials::MAX_COOKIES,
                'maxNameLength'         => Credentials::MAX_HEADER_NAME,
                'nameCharset'           => Credentials::NAME_CHARSET,
                'maxHeaderValueBytes'   => Credentials::MAX_HEADER_VALUE,
                'maxCookieValueBytes'   => Credentials::MAX_COOKIE_VALUE,
                'maxCookiePathLength'   => Credentials::MAX_COOKIE_PATH,
                'refusedHeaders'        => Credentials::REFUSED_HEADERS,
                'refusedHeaderPrefixes' => Credentials::REFUSED_PREFIXES,
                'cookieValueCharset'    => Credentials::COOKIE_VALUE_CHARSET,
            ],
            'timeouts' => [
                'renderSeconds'          => $config->renderTimeout,
                'queueWaitSeconds'       => $config->queueWait,
                'suggestedClientSeconds' => $config->queueWait + $config->renderTimeout + self::TRANSFER_ALLOWANCE,
            ],
            'key' => [
                'id'                 => $principal->id,
                'name'               => $principal->name,
                'rateLimitPerMinute' => $principal->rateLimit,
                'allowCredentials'   => $principal->allowCredentials,
                'credentialHeaders'  => $principal->allowCredentials ? array_values($principal->credentialHeaders) : [],
                'credentialCookies'  => $principal->allowCredentials ? array_values($principal->credentialCookies) : [],
            ],
        ];
    }
}
