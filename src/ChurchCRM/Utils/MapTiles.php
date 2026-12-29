<?php

namespace ChurchCRM\Utils;

use ChurchCRM\dto\SystemConfig;

/**
 * The raster tile server behind every map (the `sMapTileUrl` setting).
 */
class MapTiles
{
    public const string DEFAULT_URL = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';

    public static function getUrl(): string
    {
        return self::normalize((string) SystemConfig::getValue('sMapTileUrl'));
    }

    /**
     * Anything but an https URL with {z}, {x} and {y} falls back to OpenStreetMap.
     * The host is restricted because it is written into the Content-Security-Policy header.
     */
    public static function normalize(string $url): string
    {
        $url = trim($url);
        $isValid = preg_match('#^https://[A-Za-z0-9.-]+(:\d+)?/[^\s<>"\']*$#D', $url) === 1
            && str_contains($url, '{z}')
            && str_contains($url, '{x}')
            && str_contains($url, '{y}');

        return $isValid ? $url : self::DEFAULT_URL;
    }

    /** Scheme, host and port, for the CSP img-src directive. */
    public static function getOrigin(string $url): string
    {
        return implode('/', \array_slice(explode('/', $url), 0, 3));
    }
}
