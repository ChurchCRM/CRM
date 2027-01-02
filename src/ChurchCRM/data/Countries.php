<?php

namespace ChurchCRM\data;

use ChurchCRM\dto\SystemConfig;

class Countries
{
    private const array LEGACY_ALIASES = [
        'US'            => 'US',
        'USA'           => 'US',
        'United States' => 'US',
    ];
    private static ?array $countries = null;

    private static function initializeCountries(): void
    {
        if (self::$countries !== null) {
            return;
        }

        $data = json_decode(file_get_contents(__DIR__ . '/countries.json'), true, 512, JSON_THROW_ON_ERROR);
        self::$countries = [];
        foreach ($data as $code => $entry) {
            self::$countries[$code] = Country::fromArray($code, $entry);
        }
    }

    private static function getSingleName(Country $Country): string
    {
        return $Country->getCountryName();
    }

    public static function getNames(): array
    {
        self::initializeCountries();

        return array_map(self::getSingleName(...), self::$countries);
    }

    public static function getAll(): array
    {
        self::initializeCountries();

        return self::$countries;
    }

    public static function getCountry(string $CountryCode): Country
    {
        self::initializeCountries();

        return self::$countries[$CountryCode];
    }

    public static function getCountryByName(?string $CountryName): ?Country
    {
        if (empty($CountryName)) {
            return null;
        }

        self::initializeCountries();
        $result = array_filter(self::$countries, fn ($e): bool => $e->getCountryName() === $CountryName);
        if (count($result) === 1) {
            // Note that array_values() is needed because array_filter does not return a continuous array
            return array_values($result)[0];
        }

        throw new \Exception(gettext('Invalid country name supplied'));
    }

    /**
     * Normalize a stored country value to an ISO 3166-1 alpha-2 code.
     *
     * Legacy data may contain aliases like 'USA', full names like 'United States',
     * or English names without the list's native suffix ('Germany' for
     * 'Germany (Deutschland)', in any case) instead of the canonical 2-letter code.
     * This method resolves those variants so callers can compare consistently
     * against sDefaultCountry (which always stores an ISO code).
     *
     * Returns the original value unchanged when it cannot be resolved, so display
     * code can still render something meaningful for truly unknown values.
     */
    public static function toISO(?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        self::initializeCountries();

        // Already a valid ISO code
        if (isset(self::$countries[$value])) {
            return $value;
        }

        // Known legacy aliases not resolvable by name lookup
        if (isset(self::LEGACY_ALIASES[$value])) {
            return self::LEGACY_ALIASES[$value];
        }

        // Try resolving by full country name (e.g. 'United States' -> 'US')
        try {
            $country = self::getCountryByName($value);
            if ($country !== null) {
                return $country->getCountryCode();
            }
        } catch (\Exception) {
            // Unknown name — fall through to return original value
        }

        $englishName = mb_strtolower($value);
        foreach (self::$countries as $code => $country) {
            if (mb_strtolower(self::withoutNativeName($country->getCountryName())) === $englishName) {
                return $code;
            }
        }

        return $value;
    }

    /**
     * The display name for a stored country. A code or alias becomes the English
     * name ('US' and 'USA' show as 'United States', 'DE' as 'Germany'); a stored
     * name or an unknown value is shown exactly as stored.
     */
    public static function toName(?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        self::initializeCountries();
        $code = self::LEGACY_ALIASES[$value] ?? $value;
        if (!isset(self::$countries[$code])) {
            return $value;
        }

        return self::withoutNativeName(self::$countries[$code]->getCountryName());
    }

    /**
     * Drop the native name the list labels carry in a trailing parenthetical:
     * 'Germany (Deutschland)' -> 'Germany', 'Congo (DRC) (Jamhuri ya ...)' -> 'Congo (DRC)'.
     */
    private static function withoutNativeName(string $label): string
    {
        if (!str_ends_with($label, ')')) {
            return $label;
        }

        $depth = 0;
        for ($i = strlen($label) - 1; $i > 0; $i--) {
            if ($label[$i] === ')') {
                $depth++;
            } elseif ($label[$i] === '(' && --$depth === 0) {
                return rtrim(substr($label, 0, $i));
            }
        }

        return $label;
    }

    /**
     * The value to save when a form submits $submitted for a record that holds $stored.
     * The country select posts codes while many records hold names, so $stored is kept
     * when both resolve to the same country; otherwise an unchanged save would rewrite
     * the record and count as an address change.
     */
    public static function keepStoredIfSame(?string $stored, ?string $submitted): ?string
    {
        return self::toISO($stored) === self::toISO($submitted) ? $stored : $submitted;
    }

    /**
     * Returns true when $country is a foreign country relative to the
     * configured default country (sDefaultCountry).
     * Returns false for blank/null input (treat missing country as domestic).
     * Applies toISO() to BOTH sides so legacy stored values (e.g. "United States"
     * stored as sDefaultCountry) are handled correctly.
     */
    public static function isForeign(?string $country): bool
    {
        if (empty($country)) {
            return false;
        }
        $default = SystemConfig::getValue('sDefaultCountry');
        if (empty($default)) {
            return true;
        }

        return self::toISO($country) !== self::toISO($default);
    }
}
