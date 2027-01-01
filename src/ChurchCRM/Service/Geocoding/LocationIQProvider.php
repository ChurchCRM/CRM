<?php

namespace ChurchCRM\Service\Geocoding;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Utils\VersionUtils;

/**
 * LocationIQ forward geocoder (worldwide, bring-your-own API key).
 * Free tier permits permanent storage with attribution
 * ("Search by LocationIQ.com" + OpenStreetMap).
 *
 * Automatically skipped when `sLocationIQApiKey` is empty.
 *
 * @see https://docs.locationiq.com/reference/search
 */
class LocationIQProvider extends AbstractHttpGeocoder
{
    public const NAME = 'LocationIQ';

    public const API_KEY_CONFIG_KEY = 'sLocationIQApiKey';

    private const string ENDPOINT = 'https://us1.locationiq.com/v1/search';

    private const int TIMEOUT_SECONDS = 10;

    public function __construct(private readonly ?string $apiKeyOverride = null)
    {
        parent::__construct();
    }

    public function getName(): string
    {
        return self::NAME;
    }

    public function supports(?string $country): bool
    {
        return $this->resolveApiKey() !== '';
    }

    public function geocode(string $street, ?string $city, ?string $state, ?string $zip, ?string $country, int $timeoutSeconds = self::TIMEOUT_SECONDS): GeocodeOutcome
    {
        $apiKey = $this->resolveApiKey();
        if ($apiKey === '') {
            return GeocodeOutcome::notFound();
        }

        $query = self::buildQuery($street, $city, $state, $zip, $country);
        if ($query === '') {
            return GeocodeOutcome::notFound();
        }

        $url = self::ENDPOINT . '?' . http_build_query([
            'key' => $apiKey,
            'q' => $query,
            'format' => 'json',
            'limit' => 1,
            'addressdetails' => 1,
        ]);

        // fetchJson() logs only provider name and HTTP status — never the URL or API key.
        $response = $this->fetchJson(
            $url,
            ['User-Agent: ChurchCRM/' . VersionUtils::getInstalledVersion() . ' (+https://churchcrm.io)'],
            min($timeoutSeconds, self::TIMEOUT_SECONDS)
        );
        if ($response->data === null) {
            if ($response->status === 401 || $response->status === 403) {
                $this->logger->warning(
                    'Geocoding: LocationIQ rejected the configured API key',
                    ['provider' => self::NAME, 'status' => $response->status]
                );

                // Non-definitive failure so FamilyService does not permanently mark the
                // address as missing and GeocoderChain can still fall back to later providers.
                return GeocodeOutcome::unavailable();
            }

            return $this->failureOutcome($response);
        }

        $first = $response->data[0] ?? null;
        if (
            !\is_array($first)
            || !isset($first['lat'], $first['lon'])
            || !is_numeric($first['lat'])
            || !is_numeric($first['lon'])
        ) {
            return GeocodeOutcome::notFound();
        }

        return GeocodeOutcome::found(new GeocodeResult(
            (float) $first['lat'],
            (float) $first['lon'],
            self::NAME,
            self::addressParts($first['address'] ?? null)
        ));
    }

    protected function resolveApiKey(): string
    {
        if ($this->apiKeyOverride !== null) {
            return trim($this->apiKeyOverride);
        }

        try {
            return trim((string) SystemConfig::getValue(self::API_KEY_CONFIG_KEY));
        } catch (\Throwable) {
            return '';
        }
    }

    private static function buildQuery(string $street, ?string $city, ?string $state, ?string $zip, ?string $country): string
    {
        $parts = [];
        foreach ([$street, $city, $state, $zip, $country] as $part) {
            $trimmed = trim((string) $part);
            if ($trimmed !== '') {
                $parts[] = $trimmed;
            }
        }

        return implode(', ', $parts);
    }

    /**
     * Map LocationIQ's Nominatim-compatible "address" object into GeocodeResult fields.
     *
     * @return array{street?: string, houseNumber?: string, city?: string, state?: string, stateCode?: string, zip?: string, country?: string, countryCode?: string}
     */
    private static function addressParts(mixed $address): array
    {
        if (!\is_array($address)) {
            return [];
        }

        return array_filter([
            'street'      => trim(($address['house_number'] ?? '') . ' ' . ($address['road'] ?? '')),
            'city'        => (string) ($address['city'] ?? $address['town'] ?? $address['village'] ?? $address['hamlet'] ?? ''),
            'state'       => (string) ($address['state'] ?? ''),
            'stateCode'   => (string) preg_replace('/^[A-Z]{2}-/', '', (string) ($address['ISO3166-2-lvl4'] ?? '')),
            'zip'         => (string) ($address['postcode'] ?? ''),
            'country'     => (string) ($address['country'] ?? ''),
            'countryCode' => strtoupper((string) ($address['country_code'] ?? '')),
        ], static fn (string $value): bool => $value !== '') + ['houseNumber' => trim((string) ($address['house_number'] ?? ''))];
    }
}
