<?php

namespace ChurchCRM\Utils;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Plugin\PluginManager;
use ChurchCRM\Service\TelemetryService;

/**
 * The Content-Security-Policy and framing headers every HTML response carries.
 */
class ContentSecurityPolicy
{
    /** Directives a plugin may extend. Everything else stays fixed. */
    public const array PLUGIN_DIRECTIVES = [
        'script-src',
        'style-src',
        'img-src',
        'media-src',
        'frame-src',
        'worker-src',
        'font-src',
        'connect-src',
    ];

    /**
     * Keeps valid directive/origin pairs from plugin manifests: scheme://host[:port] with an
     * optional leading "*." wildcard. Quotes, spaces and semicolons never pass, so a manifest
     * cannot inject a directive or a keyword such as 'unsafe-inline'.
     *
     * @param array<int, mixed> $declarations one `cspOrigins` value per enabled plugin
     *
     * @return array<string, array<int, string>>
     */
    public static function mergePluginOrigins(array $declarations): array
    {
        $merged = [];
        foreach ($declarations as $declaration) {
            if (!is_array($declaration)) {
                continue;
            }
            foreach ($declaration as $directive => $origins) {
                if (!in_array($directive, self::PLUGIN_DIRECTIVES, true) || !is_array($origins)) {
                    continue;
                }
                foreach ($origins as $origin) {
                    if (is_string($origin) && self::isValidOrigin($origin)) {
                        $merged[$directive][$origin] = $origin;
                    }
                }
            }
        }

        return array_map('array_values', $merged);
    }

    public static function isValidOrigin(string $origin): bool
    {
        return preg_match('#^(https|wss)://(\*\.)?[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?(:\d{1,5})?$#D', $origin) === 1;
    }

    /**
     * @param array<string, array<int, string>> $pluginOrigins
     *
     * @return array<int, string> directives in header order
     */
    public static function directives(bool $allowFraming = false, ?array $pluginOrigins = null): array
    {
        $pluginOrigins ??= PluginManager::getCspOrigins();
        $telemetryEnabled = TelemetryService::isEnabled();

        // PostHog serves assets from the -assets subdomain: https://us-assets.i.posthog.com
        $posthogAssetsDomain = $telemetryEnabled
            ? preg_replace('/(.i\.posthog\.com)/', '-assets$1', TelemetryService::POSTHOG_ENDPOINT)
            : '';

        $sources = [
            'script-src' => ["'self'", "'nonce-" . SystemURLs::getCSPNonce() . "'", 'browser-update.org'],
            'style-src' => ["'self'", "'unsafe-inline'", 'fonts.googleapis.com'],
            'img-src' => [
                "'self'", 'data:', 'blob:', 'https://secure.gravatar.com', 'https://tile.openstreetmap.org',
                'https://*.tile.openstreetmap.org', MapTiles::getOrigin(MapTiles::getUrl()),
            ],
            'media-src' => ["'self'"],
            'frame-src' => ["'self'"],
            // heic-to converts iPhone photos in a worker it starts from a blob: URL.
            'worker-src' => ["'self'", 'blob:'],
            'font-src' => ["'self'", 'data:', 'fonts.gstatic.com'],
            'connect-src' => ["'self'", 'blob:'],
        ];
        if ($telemetryEnabled) {
            $sources['script-src'][] = $posthogAssetsDomain;
            $sources['connect-src'][] = TelemetryService::POSTHOG_ENDPOINT;
            $sources['connect-src'][] = $posthogAssetsDomain;
        }
        foreach ($pluginOrigins as $directive => $origins) {
            if (isset($sources[$directive])) {
                $sources[$directive] = array_values(array_unique(array_merge($sources[$directive], $origins)));
            }
        }

        $csp = ["default-src 'self'"];
        foreach (['script-src', 'style-src', 'img-src', 'media-src', 'frame-src', 'worker-src', 'font-src', 'connect-src'] as $directive) {
            if ($directive === 'style-src') {
                $csp[] = "object-src 'none'";
            }
            $csp[] = $directive . ' ' . implode(' ', $sources[$directive]);
        }
        $csp[] = "base-uri 'self'";
        $csp[] = "form-action 'self'";

        if ($allowFraming) {
            // Strip CSP structural characters (;) and header newlines before injecting an admin-set value.
            $csp[] = 'frame-ancestors ' . preg_replace('/[;\r\n]/', '', SystemConfig::getValue('sCalendarEmbedOrigins') ?: '*');
        } else {
            $csp[] = "frame-ancestors 'self'";
        }
        $csp[] = 'report-uri ' . SystemURLs::getRootPath() . '/api/public/csp-report';

        return $csp;
    }

    /**
     * Headers for an HTML response, name => value.
     *
     * @return array<string, string>
     */
    public static function headers(bool $allowFraming = false): array
    {
        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            (SystemConfig::getBooleanValue('bEnforceCSP') ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only')
                => implode('; ', self::directives($allowFraming)),
        ];
        if (!$allowFraming) {
            $headers['X-Frame-Options'] = 'SAMEORIGIN';
        }
        if (RequestUtils::isHttps()) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000';
        }

        return $headers;
    }

    public static function send(bool $allowFraming = false): void
    {
        foreach (self::headers($allowFraming) as $name => $value) {
            header($name . ': ' . $value);
        }
    }
}
