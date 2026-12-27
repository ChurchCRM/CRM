<?php

namespace ChurchCRM\Service\Geocoding;

use ChurchCRM\data\Countries;
use ChurchCRM\data\States;
use ChurchCRM\Utils\GeoUtils;

/**
 * Says which parts of a stored address differ from the address a provider matched.
 * Case, punctuation, accents, street suffix spelling and unit numbers are not differences.
 */
final class AddressComparator
{
    private const array STREET_SUFFIXES = [
        'street' => 'st', 'avenue' => 'ave', 'av' => 'ave', 'road' => 'rd', 'drive' => 'dr', 'boulevard' => 'blvd',
        'lane' => 'ln', 'court' => 'ct', 'circle' => 'cir', 'place' => 'pl', 'terrace' => 'ter', 'terr' => 'ter',
        'parkway' => 'pkwy', 'trail' => 'trl', 'highway' => 'hwy', 'square' => 'sq', 'route' => 'rte',
    ];

    private const array SUFFIX_TOKENS = ['st', 'ave', 'rd', 'dr', 'blvd', 'ln', 'ct', 'cir', 'pl', 'ter', 'pkwy', 'trl', 'hwy', 'sq', 'way', 'loop', 'run', 'path', 'walk', 'row'];

    private const array STREET_WORDS = [
        'north' => 'n', 'south' => 's', 'east' => 'e', 'west' => 'w',
        'northeast' => 'ne', 'northwest' => 'nw', 'southeast' => 'se', 'southwest' => 'sw',
        'first' => '1st', 'second' => '2nd', 'third' => '3rd', 'fourth' => '4th', 'fifth' => '5th', 'sixth' => '6th',
        'seventh' => '7th', 'eighth' => '8th', 'ninth' => '9th', 'tenth' => '10th',
        'saint' => 'st', 'fort' => 'ft', 'mount' => 'mt',
    ];

    private const array UPPERCASE_TOKENS = ['N', 'S', 'E', 'W', 'NE', 'NW', 'SE', 'SW', 'PO', 'FM', 'CR', 'SR', 'US', 'RM'];

    private const array POSTAL_STATE_COUNTRIES = ['US', 'CA', 'AU'];

    private const string UNIT_PATTERN = '/(?:\s*#\s*[\w-]+|\s+(?:apt|apartment|unit|suite|ste|lot|bldg|building|floor|fl|rm|room)(?!\p{L})\.?\s*#?\s*[\w-]+)+$/iu';

    /**
     * The values the matched address suggests, keyed by the field they would replace.
     * A field the provider did not answer, or that cannot be compared reliably, is left out.
     *
     * @param array{street: string, city: string, state: string, zip: string, country: string} $stored
     * @param array{street?: string, houseNumber?: string, city?: string, state?: string, stateCode?: string, zip?: string, country?: string, countryCode?: string} $matched
     *
     * @return array{street?: string, city?: string, state?: string, zip?: string, country?: string}
     */
    public static function differences(array $stored, array $matched): array
    {
        $storedCountry = Countries::toISO(trim($stored['country']));
        $matchedCountry = self::countryCode($matched);

        $storedStreet = trim($stored['street']);
        $matchedStreet = trim($matched['street'] ?? '');
        $storedNumber = self::houseNumberPosition($storedStreet);
        $matchedNumber = self::houseNumberPosition($matchedStreet);
        // Without a house number the provider matched a road or a town, not this address.
        // "Highway 50" ends in a number too, so it does not answer for "12 Main St".
        if (($matched['houseNumber'] ?? null) === '' || $matchedNumber === null || ($storedNumber === 'first' && $matchedNumber !== 'first')) {
            return $storedCountry === '' && $matchedCountry !== null ? ['country' => $matchedCountry] : [];
        }

        $differences = [];
        if ($matchedCountry !== null && $storedCountry !== $matchedCountry) {
            $differences['country'] = $matchedCountry;
        }

        $country = $matchedCountry ?? ($storedCountry !== '' ? $storedCountry : GeocoderChain::resolveCountry(null));
        $country = Countries::toISO($country);

        if ($matchedStreet !== '' && self::streetDiffers($storedStreet, $matchedStreet)) {
            $suggested = self::readableCase($matchedStreet);
            if ($storedNumber === 'last' && $matchedNumber === 'first') {
                $suggested = preg_replace('/^(\S+)\s+(.+)$/u', '$2 $1', $suggested) ?? $suggested;
            }
            $differences['street'] = self::withStoredUnit($suggested, $storedStreet);
        }

        $matchedCity = trim($matched['city'] ?? '');
        if ($matchedCity !== '' && self::cityKey($stored['city']) !== self::cityKey($matchedCity)) {
            $differences['city'] = self::readableCase($matchedCity);
        }

        $state = self::suggestedState($country, trim($stored['state']), $matched);
        if ($state !== null) {
            $differences['state'] = $state;
        }

        $matchedZip = trim($matched['zip'] ?? '');
        if ($matchedZip !== '' && self::zipDiffers($country, $stored['zip'], $matchedZip)) {
            $differences['zip'] = $matchedZip;
        }

        return $differences;
    }

    private static function countryCode(array $matched): ?string
    {
        foreach (['countryCode', 'country'] as $key) {
            $code = Countries::toISO(trim($matched[$key] ?? ''));
            if (isset(Countries::getAll()[$code])) {
                return $code;
            }
        }

        return null;
    }

    /** @return 'first'|'last'|null "12 Main St", "Hauptstraße 12", or no house number */
    private static function houseNumberPosition(string $street): ?string
    {
        $street = explode(',', $street)[0];
        $street = trim(substr($street, 0, strlen($street) - strlen(self::unit($street))));
        if (preg_match('/^\d+[A-Za-z]?(?:[-\/]\w+)?\s+\S/u', $street) === 1) {
            return 'first';
        }

        return preg_match('/\p{L}\.?\s+\d+(?:[-\/]\w+|\s?\p{L})?$/u', $street) === 1 ? 'last' : null;
    }

    /** The trailing unit of a street line without a comma, with its leading space. */
    private static function unit(string $street): string
    {
        if (preg_match(self::UNIT_PATTERN, $street, $match) !== 1) {
            return '';
        }

        // "11200 RM 620" is a road: a unit never leaves the house number standing alone.
        return preg_match('/^\s*\d+\s*$/', substr($street, 0, -strlen($match[0]))) === 1 ? '' : $match[0];
    }

    private static function streetDiffers(string $stored, string $matched): bool
    {
        if (preg_match('/^\s*(?:p\.?\s*o\.?\s*)?box\b/i', $stored) === 1) {
            return false;
        }

        $a = self::streetTokens($stored);
        $b = self::streetTokens($matched);
        if (implode('', $a) === implode('', $b)) {
            return false;
        }

        // One side leaving the suffix off ("12 Main" / "12 MAIN ST") is not a different street.
        [$short, $long] = count($a) < count($b) ? [$a, $b] : [$b, $a];

        return !(count($long) === count($short) + 1
            && in_array($long[count($long) - 1], self::SUFFIX_TOKENS, true)
            && array_slice($long, 0, -1) === $short);
    }

    /** @return list<string> */
    private static function streetTokens(string $street): array
    {
        $street = explode(',', $street)[0];
        $street = substr($street, 0, strlen($street) - strlen(self::unit($street)));
        $words = self::words(GeoUtils::normalizeStreet($street));
        // "Hauptstraße 12" and "12 Hauptstraße" are the same address.
        if (count($words) > 1 && preg_match('/^\d/', $words[0]) !== 1 && preg_match('/^\d+\p{L}?$/u', $words[count($words) - 1]) === 1) {
            array_unshift($words, array_pop($words));
        }

        return array_map(
            static fn (string $word): string => self::STREET_SUFFIXES[$word] ?? self::STREET_WORDS[$word] ?? $word,
            $words,
        );
    }

    private static function cityKey(string $city): string
    {
        $words = self::words(preg_replace('/^\s*city of\s+/i', '', $city) ?? $city);

        return implode('', array_map(static fn (string $word): string => self::STREET_WORDS[$word] ?? $word, $words));
    }

    /** @return list<string> lower-case words without accents or punctuation */
    private static function words(string $value): array
    {
        $ascii = \Normalizer::normalize($value, \Normalizer::FORM_D) ?: $value;
        $ascii = preg_replace('/\p{Mn}+/u', '', $ascii) ?? $ascii;
        $ascii = str_replace(['.', "'", '’'], '', mb_strtolower($ascii));

        return array_values(preg_split('/[^\p{L}\p{N}]+/u', $ascii, -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    /**
     * A state is only compared where the country has a state list.
     *
     * @param array<string, mixed> $matched
     */
    private static function suggestedState(string $country, string $stored, array $matched): ?string
    {
        $states = (new States($country))->getAll();
        if ($states === []) {
            return null;
        }

        $code = static function (string $value) use ($states): ?string {
            $key = implode('', self::words($value));
            if ($key === '') {
                return null;
            }
            foreach ($states as $stateCode => $name) {
                if ($key === implode('', self::words((string) $stateCode)) || $key === implode('', self::words($name))) {
                    return (string) $stateCode;
                }
            }

            return null;
        };

        $matchedCode = $code($matched['stateCode'] ?? '') ?? $code($matched['state'] ?? '');
        $storedCode = $code($stored);
        // Elsewhere a blank state or a county in its place is how addresses are normally written.
        if ($matchedCode === null || ($storedCode === null && !in_array($country, self::POSTAL_STATE_COUNTRIES, true))) {
            return null;
        }

        return $storedCode === $matchedCode ? null : $matchedCode;
    }

    private static function zipDiffers(string $country, string $stored, string $matched): bool
    {
        // Nominatim lists several postcodes for a way that crosses them.
        if (strpbrk($matched, ';,:') !== false) {
            return false;
        }

        $key = static fn (string $zip): string => strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $zip) ?? '');
        $a = $key($stored);
        $b = $key($matched);
        if ($country === 'US') {
            return substr($a, 0, 5) !== substr($b, 0, 5);
        }

        return $a === '' || !str_starts_with($a, $b);
    }

    /** Census answers in capitals; "350 5TH AVE" is offered as "350 5th Ave". */
    private static function readableCase(string $value): string
    {
        if (preg_match('/\p{Ll}/u', $value) === 1) {
            return $value;
        }

        return implode(' ', array_map(static function (string $word): string {
            if (in_array($word, self::UPPERCASE_TOKENS, true)) {
                return $word;
            }
            if (preg_match('/^\d/', $word) === 1) {
                return mb_strtolower($word);
            }

            return mb_convert_case($word, MB_CASE_TITLE);
        }, explode(' ', $value)));
    }

    /** Providers match the building, so the unit the person stored is carried over. */
    private static function withStoredUnit(string $suggested, string $stored): string
    {
        $comma = strpos($stored, ',');
        $head = $comma === false ? $stored : substr($stored, 0, $comma);
        $tail = $comma === false ? '' : substr($stored, $comma);

        return $suggested . self::unit($head) . $tail;
    }
}
