<?php

namespace ChurchCRM\dto;

use ChurchCRM\Service\ChurchLogoService;
use ChurchCRM\Utils\GeoUtils;

/**
 * Strongly-typed accessors for the church-identity portion of SystemConfig
 * (`sChurchName`, `sChurchAddress`, ...). Each string getter always
 * returns a trimmed string — never null — so callers don't need to cast,
 * trim, or null-check at every use site. An unset/whitespace-only config
 * value surfaces as `""` and callers can apply `?:` fallbacks cleanly.
 */
class ChurchMetaData
{
    private const array SOCIAL_NETWORKS = [
        ['id' => 'x', 'label' => 'X', 'config' => 'sChurchX', 'icon' => 'fa-brands fa-x-twitter'],
        ['id' => 'youtube', 'label' => 'YouTube', 'config' => 'sChurchYouTube', 'icon' => 'fa-brands fa-youtube'],
        ['id' => 'facebook', 'label' => 'Facebook', 'config' => 'sChurchFacebook', 'icon' => 'fa-brands fa-facebook'],
        ['id' => 'instagram', 'label' => 'Instagram', 'config' => 'sChurchInstagram', 'icon' => 'fa-brands fa-instagram'],
    ];

    private const string EMAIL_LOGO = '/Images/churchcrm-logo-ink-blue-180x60.png';
    private const string BUNDLED_LOGO = '/Images/churchcrm-logo-ink-blue.svg';

    private static function readString(string $key): string
    {
        return trim((string) SystemConfig::getValue($key));
    }

    public static function getChurchName(): string
    {
        return self::readString('sChurchName');
    }

    public static function getChurchFullAddress(): string
    {
        $address = [];
        if (self::getChurchAddress() !== '') {
            $address[] = self::getChurchAddress();
        }

        if (self::getChurchCity() !== '') {
            $address[] = self::getChurchCity() . ',';
        }

        if (self::getChurchState() !== '') {
            $address[] = self::getChurchState();
        }

        if (self::getChurchZip() !== '') {
            $address[] = self::getChurchZip();
        }
        if (self::getChurchCountry() !== '') {
            $address[] = self::getChurchCountry();
        }

        return implode(' ', $address);
    }

    public static function getChurchAddress(): string
    {
        return self::readString('sChurchAddress');
    }

    public static function getChurchCity(): string
    {
        return self::readString('sChurchCity');
    }

    public static function getChurchState(): string
    {
        return self::readString('sChurchState');
    }

    public static function getChurchZip(): string
    {
        return self::readString('sChurchZip');
    }

    public static function getChurchCountry(): string
    {
        return self::readString('sChurchCountry');
    }

    public static function getChurchEmail(): string
    {
        return self::readString('sChurchEmail');
    }

    public static function getChurchPhone(): string
    {
        return self::readString('sChurchPhone');
    }

    public static function getChurchWebSite(): string
    {
        return self::readString('sChurchWebSite');
    }

    public static function getChurchTaxId(): string
    {
        return self::readString('sChurchTaxId');
    }

    public static function getChurchSocialLinks(): array
    {
        $links = [];
        foreach (self::SOCIAL_NETWORKS as $network) {
            $url = self::readString($network['config']);
            if ($url === '') {
                continue;
            }

            $links[] = [
                'id'    => $network['id'],
                'label' => $network['label'],
                'url'   => $url,
                'icon'  => $network['icon'],
            ];
        }

        return $links;
    }

    public static function getChurchSocialNetworkFields(): array
    {
        $fields = [];
        foreach (self::SOCIAL_NETWORKS as $network) {
            $fields[] = $network + ['url' => self::readString($network['config'])];
        }

        return $fields;
    }

    public static function isValidSocialUrl(string $url): bool
    {
        if ($url === '') {
            return true;
        }

        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host   = parse_url($url, PHP_URL_HOST);

        return strtolower((string) $scheme) === 'https' && !empty($host);
    }

    /**
     * Absolute URL of the church logo: the uploaded logo,
     * else a valid `sChurchLogoURL`, else the bundled ChurchCRM logo.
     */
    public static function getChurchLogoURL(bool $forEmail = false): string
    {
        $uploaded = ChurchLogoService::getUrlPath();
        if ($uploaded === null) {
            $configured = self::readString('sChurchLogoURL');
            if ($configured !== '' && filter_var($configured, FILTER_VALIDATE_URL) !== false) {
                return $configured;
            }
        }

        return SystemURLs::getURL() . ($uploaded ?? ($forEmail ? self::EMAIL_LOGO : self::BUNDLED_LOGO));
    }

    /**
     * Root-relative URL of the church logo for the application's own pages:
     * the uploaded logo, else the bundled ChurchCRM logo. Never the remote
     * `sChurchLogoURL`, which the CSP `img-src 'self'` would block.
     */
    public static function getChurchLogoPath(): string
    {
        return SystemURLs::getRootPath() . (ChurchLogoService::getUrlPath() ?? self::BUNDLED_LOGO);
    }

    public static function getChurchLatitude(): float
    {
        if (self::readString('iChurchLatitude') === '') {
            self::updateLatLng();
        }

        return (float) SystemConfig::getValue('iChurchLatitude');
    }

    public static function getChurchLongitude(): float
    {
        if (self::readString('iChurchLongitude') === '') {
            self::updateLatLng();
        }

        return (float) SystemConfig::getValue('iChurchLongitude');
    }

    public static function hasChurchLocation(): bool
    {
        return self::readString('iChurchLatitude') !== '' && self::readString('iChurchLongitude') !== '';
    }

    public static function getChurchTimeZone(): string
    {
        return self::readString('sTimeZone');
    }

    private static function updateLatLng(): void
    {
        if (self::getChurchFullAddress() !== '') {
            $latLng = GeoUtils::getLatLong(self::getChurchFullAddress(), null, null, null, self::readString('sChurchCountry'));
            if (!empty($latLng['Latitude']) && !empty($latLng['Longitude'])) {
                SystemConfig::setValue('iChurchLatitude', $latLng['Latitude']);
                SystemConfig::setValue('iChurchLongitude', $latLng['Longitude']);
            }
        }
    }
}
