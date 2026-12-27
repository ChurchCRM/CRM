<?php

namespace ChurchCRM\Service\Geocoding;

use ChurchCRM\data\Countries;

/** Dutch BAG addresses from PDOK Locatieserver. */
class PdokProvider extends AbstractHttpGeocoder
{
    public const NAME = 'PDOK';

    private const string ENDPOINT = 'https://api.pdok.nl/bzk/locatieserver/search/v3_1/free';

    public function getName(): string
    {
        return self::NAME;
    }

    public function supports(?string $country): bool
    {
        $country = trim((string) $country);

        return Countries::toISO($country) === 'NL' || \in_array(strtoupper($country), ['NL', 'NLD', 'NEDERLAND'], true);
    }

    public function geocode(string $street, ?string $city, ?string $state, ?string $zip, ?string $country, int $timeoutSeconds = 10): GeocodeOutcome
    {
        $parts = array_filter([trim($street), trim((string) $zip), trim((string) $city)], static fn (string $part): bool => $part !== '');
        if ($parts === []) {
            return GeocodeOutcome::notFound();
        }

        $params = ['q' => implode(' ', $parts), 'fq' => 'type:adres', 'rows' => 1];
        $response = $this->fetchJson(self::ENDPOINT . '?' . http_build_query($params), [], $timeoutSeconds);
        if ($response->data === null) {
            return $this->failureOutcome($response);
        }

        $result = $response->data['response'] ?? [];
        $point = $result['docs'][0]['centroide_ll'] ?? null;
        if (($result['numFound'] ?? 0) === 0 || !\is_string($point)
            || preg_match('/^POINT\(\s*([+-]?\d+(?:\.\d+)?)\s+([+-]?\d+(?:\.\d+)?)\s*\)$/i', $point, $matches) !== 1) {
            return GeocodeOutcome::notFound();
        }

        // PDOK returns WKT in longitude, latitude order.
        $longitude = (float) $matches[1];
        $latitude = (float) $matches[2];
        if (abs($latitude) > 90 || abs($longitude) > 180) {
            return GeocodeOutcome::notFound();
        }

        return GeocodeOutcome::found(new GeocodeResult($latitude, $longitude, self::NAME));
    }
}
