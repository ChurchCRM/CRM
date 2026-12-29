<?php

namespace ChurchCRM\Service\Geocoding;

use ChurchCRM\Bootstrapper;
use ChurchCRM\Utils\VersionUtils;

/**
 * OpenStreetMap's Nominatim service. Worldwide, free, no API key.
 * Usage policy: at most one request per second and a descriptive User-Agent.
 *
 * @see https://nominatim.org/release-docs/latest/api/Search/
 */
class NominatimGeocoder extends AbstractHttpGeocoder
{
    public const NAME = 'Nominatim';

    private const string ENDPOINT = 'https://nominatim.openstreetmap.org/search';

    public function getName(): string
    {
        return self::NAME;
    }

    /**
     * Nominatim "addresstype" values that mean the match is only a locality
     * (the street was not found and Nominatim fell back to the city, county,
     * postcode...). A free-form query happily returns these, and a pin on the
     * wrong town is worse than no pin, so they are rejected.
     */
    private const array LOCALITY_ADDRESS_TYPES = [
        'city', 'town', 'village', 'hamlet', 'suburb', 'neighbourhood', 'quarter', 'borough',
        'municipality', 'county', 'state', 'region', 'province', 'country', 'postcode', 'administrative',
    ];

    public function geocode(string $street, ?string $city, ?string $state, ?string $zip, ?string $country, int $timeoutSeconds = 10): GeocodeOutcome
    {
        $baseParams = [
            'format' => 'json',
            'limit' => 1,
            'addressdetails' => 1,
            'accept-language' => Bootstrapper::getCurrentLocale()->getShortLocale(),
        ];

        $freeFormParts = [trim($street)];
        foreach ([$city, $state, $zip] as $part) {
            if (!empty($part)) {
                $freeFormParts[] = trim($part);
            }
        }
        // Country is deliberately left out of the free-form query - it often makes matching fail.
        $freeForm = $baseParams + ['q' => implode(', ', $freeFormParts)];

        // Structured query first when components are provided (better accuracy)
        if (!empty($city) || !empty($state) || !empty($zip)) {
            $structured = $baseParams + ['street' => trim($street)];
            if (!empty($city)) {
                $structured['city'] = trim($city);
            }
            if (!empty($state)) {
                $structured['state'] = trim($state);
            }
            if (!empty($zip)) {
                $structured['postalcode'] = trim($zip);
            }
            if (!empty($country)) {
                $structured['country'] = trim($country);
            }

            $outcome = $this->search($structured, false, $timeoutSeconds);
            if ($outcome->status !== GeocodeOutcome::NOT_FOUND) {
                return $outcome;
            }

            // Structured queries need OSM's exact street spelling; retry once
            // free-form, after the 1 req/sec pause Nominatim's policy requires.
            // The pause holds this PHP worker for a second on every miss; at
            // ChurchCRM's scale that is acceptable, and the bulk action already
            // paces itself at one family per second (FamilyService).
            $this->logger->debug('Geocoding: Nominatim structured query found nothing, retrying free-form');
            sleep(1);
        }

        return $this->search($freeForm, true, $timeoutSeconds);
    }

    /**
     * @param array<string, mixed> $params
     * @param bool $requireStreetLevel reject a result that is only a locality (see LOCALITY_ADDRESS_TYPES)
     */
    private function search(array $params, bool $requireStreetLevel, int $timeoutSeconds): GeocodeOutcome
    {
        $response = $this->fetchJson(
            self::ENDPOINT . '?' . http_build_query($params),
            ['User-Agent: ChurchCRM/' . VersionUtils::getInstalledVersion() . ' (+https://churchcrm.io)'],
            $timeoutSeconds
        );
        if ($response->data === null) {
            return $this->failureOutcome($response);
        }

        $results = $response->data;
        if ($results === [] || !isset($results[0]['lat'], $results[0]['lon'])) {
            return GeocodeOutcome::notFound();
        }

        $addressType = strtolower((string) ($results[0]['addresstype'] ?? $results[0]['type'] ?? ''));
        if ($requireStreetLevel && \in_array($addressType, self::LOCALITY_ADDRESS_TYPES, true)) {
            $this->logger->debug('Geocoding: Nominatim free-form result is only a locality (' . $addressType . '), ignoring');
            return GeocodeOutcome::notFound();
        }

        return GeocodeOutcome::found(new GeocodeResult(
            (float) $results[0]['lat'],
            (float) $results[0]['lon'],
            self::NAME,
            self::addressParts($results[0]['address'] ?? null)
        ));
    }

    /**
     * The matched address from Nominatim's "address" object. A blank house number identifies a non-building match.
     *
     * @return array{street?: string, houseNumber?: string, city?: string, state?: string, stateCode?: string, zip?: string, country?: string, countryCode?: string}
     */
    private static function addressParts(mixed $address): array
    {
        if (!\is_array($address)) {
            return [];
        }

        return array_filter([
            'street'  => trim(($address['house_number'] ?? '') . ' ' . ($address['road'] ?? '')),
            'city'    => (string) ($address['city'] ?? $address['town'] ?? $address['village'] ?? $address['hamlet'] ?? ''),
            'state'   => (string) ($address['state'] ?? ''),
            // "US-NY" -> "NY": the state name is localized, the code is not.
            'stateCode' => (string) preg_replace('/^[A-Z]{2}-/', '', (string) ($address['ISO3166-2-lvl4'] ?? '')),
            'zip'     => (string) ($address['postcode'] ?? ''),
            'country' => (string) ($address['country'] ?? ''),
            'countryCode' => strtoupper((string) ($address['country_code'] ?? '')),
        ], static fn (string $value): bool => $value !== '') + ['houseNumber' => trim((string) ($address['house_number'] ?? ''))];
    }
}
