<?php

namespace ChurchCRM\Service\Geocoding;

use ChurchCRM\data\Countries;

/**
 * Postcodes.io forward geocoder for the United Kingdom. Free, MIT-licensed,
 * no API key required, backed by Ordnance Survey and ONS data.
 *
 * Returns postcode-centroid coordinates rather than individual rooftops, so it
 * is best placed after Nominatim as a fast UK fallback.
 *
 * @see https://postcodes.io/
 */
class PostcodesIoProvider extends AbstractHttpGeocoder
{
    public const NAME = 'Postcodes.io';

    private const string ENDPOINT = 'https://api.postcodes.io/postcodes/';

    private const string COUNTRY_NAME = 'United Kingdom';

    private const string UK_POSTCODE_REGEX = '/\b([A-Z]{1,2}\d[A-Z\d]?\s*\d[A-Z]{2})\b/i';

    private const int TIMEOUT_SECONDS = 10;

    /**
     * Common UK labels that Countries::toISO() does not map to GB directly.
     *
     * @var string[]
     */
    private const array UK_ALIASES = [
        'GB',
        'UK',
        'GBR',
        'GREAT BRITAIN',
        'ENGLAND',
        'SCOTLAND',
        'WALES',
        'NORTHERN IRELAND',
    ];

    public function getName(): string
    {
        return self::NAME;
    }

    public function supports(?string $country): bool
    {
        $trimmed = trim((string) $country);
        if ($trimmed === '') {
            return false;
        }

        if (\in_array(strtoupper($trimmed), self::UK_ALIASES, true)) {
            return true;
        }

        return Countries::toISO($trimmed) === 'GB';
    }

    /**
     * Extract and normalize a UK postcode (uppercase, no spaces) from the
     * postal code field, falling back to the street/address text.
     */
    public static function extractPostcode(?string $zip, string $street = ''): ?string
    {
        foreach ([$zip, $street] as $candidate) {
            $value = trim((string) $candidate);
            if ($value === '') {
                continue;
            }
            if (preg_match(self::UK_POSTCODE_REGEX, $value, $matches) === 1) {
                $normalized = preg_replace('/\s+/', '', $matches[1]);

                return strtoupper($normalized ?? $matches[1]);
            }
        }

        return null;
    }

    public function geocode(string $street, ?string $city, ?string $state, ?string $zip, ?string $country, int $timeoutSeconds = self::TIMEOUT_SECONDS): GeocodeOutcome
    {
        $postcode = self::extractPostcode($zip, $street);
        if ($postcode === null) {
            return GeocodeOutcome::notFound();
        }

        $url = self::ENDPOINT . rawurlencode($postcode);
        $response = $this->fetchJson($url, [], min($timeoutSeconds, self::TIMEOUT_SECONDS));
        if ($response->data === null) {
            return $this->failureOutcome($response);
        }

        $result = $response->data['result'] ?? null;
        if (
            ($response->data['status'] ?? null) !== 200
            || !\is_array($result)
            || !isset($result['latitude'], $result['longitude'])
            || !is_numeric($result['latitude'])
            || !is_numeric($result['longitude'])
        ) {
            return GeocodeOutcome::notFound();
        }

        $address = array_filter([
            'city'        => (string) ($result['admin_district'] ?? $result['parish'] ?? ''),
            'state'       => (string) ($result['region'] ?? ''),
            'zip'         => (string) ($result['postcode'] ?? $postcode),
            'country'     => self::COUNTRY_NAME,
            'countryCode' => 'GB',
        ], static fn (string $value): bool => $value !== '');

        return GeocodeOutcome::found(new GeocodeResult(
            (float) $result['latitude'],
            (float) $result['longitude'],
            self::NAME,
            $address
        ));
    }
}
