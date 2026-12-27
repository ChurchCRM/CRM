<?php

namespace ChurchCRM\data;

use ChurchCRM\dto\SystemConfig;

/**
 * Coins and bills a church counts for its currency: the denominations each central bank or mint
 * issues today. A currency the table does not know counts in US dollars.
 */
final class CashDenominations
{
    public const string FALLBACK = 'USD';

    private const array TABLE = [
        'USD' => ['coins' => [0.01, 0.05, 0.10, 0.25, 0.50, 1.00], 'bills' => [1, 2, 5, 10, 20, 50, 100]],
        'CAD' => ['coins' => [0.05, 0.10, 0.25, 0.50, 1.00, 2.00], 'bills' => [5, 10, 20, 50, 100]],
        'AUD' => ['coins' => [0.05, 0.10, 0.20, 0.50, 1.00, 2.00], 'bills' => [5, 10, 20, 50, 100]],
        'NZD' => ['coins' => [0.10, 0.20, 0.50, 1.00, 2.00], 'bills' => [5, 10, 20, 50, 100]],
        'EUR' => ['coins' => [0.01, 0.02, 0.05, 0.10, 0.20, 0.50, 1.00, 2.00], 'bills' => [5, 10, 20, 50, 100, 200]],
        'GBP' => ['coins' => [0.01, 0.02, 0.05, 0.10, 0.20, 0.50, 1.00, 2.00], 'bills' => [5, 10, 20, 50]],
        'CHF' => ['coins' => [0.05, 0.10, 0.20, 0.50, 1.00, 2.00, 5.00], 'bills' => [10, 20, 50, 100, 200, 1000]],
        'BRL' => ['coins' => [0.05, 0.10, 0.25, 0.50, 1.00], 'bills' => [2, 5, 10, 20, 50, 100, 200]],
        'INR' => ['coins' => [0.50, 1.00, 2.00, 5.00, 10.00, 20.00], 'bills' => [10, 20, 50, 100, 200, 500]],
        'SEK' => ['coins' => [1.00, 2.00, 5.00, 10.00], 'bills' => [20, 50, 100, 200, 500, 1000]],
        'DKK' => ['coins' => [0.50, 1.00, 2.00, 5.00, 10.00, 20.00], 'bills' => [50, 100, 200, 500]],
        'JPY' => ['coins' => [1.00, 5.00, 10.00, 50.00, 100.00, 500.00], 'bills' => [1000, 2000, 5000, 10000]],
    ];

    /** ISO 4217 currencies without a minor unit: their coins print as whole amounts. */
    private const array ZERO_DECIMAL = ['JPY'];

    private const array SYMBOLS = [
        '€' => 'EUR',
        '£' => 'GBP',
        'R$' => 'BRL',
        '₹' => 'INR',
        'US$' => 'USD',
        'CA$' => 'CAD',
        'C$' => 'CAD',
        'A$' => 'AUD',
        'AU$' => 'AUD',
        'NZ$' => 'NZD',
        'JP¥' => 'JPY',
    ];

    /** Symbols several currencies share resolve by the church country; '*' is any other country. */
    private const array SHARED_SYMBOLS = [
        '$' => ['CA' => 'CAD', 'AU' => 'AUD', 'NZ' => 'NZD', '*' => 'USD'],
        'KR' => ['SE' => 'SEK', 'DK' => 'DKK', '*' => self::FALLBACK],
        'KR.' => ['SE' => 'SEK', 'DK' => 'DKK', '*' => self::FALLBACK],
        '¥' => ['CN' => self::FALLBACK, '*' => 'JPY'],
    ];

    /**
     * @return array{coins: list<float>, bills: list<int>, decimals: int}
     */
    public static function forChurch(): array
    {
        return self::forCurrency(self::churchCurrencyCode());
    }

    /**
     * The church's ISO 4217 currency code, derived from the configured currency
     * symbol and church country; USD when the symbol names no known currency.
     */
    public static function churchCurrencyCode(): string
    {
        $country = Countries::toISO(SystemConfig::getValue('sChurchCountry'));

        return self::currencyCode(SystemConfig::getValue('sCurrencySymbol'), $country);
    }

    /**
     * The ISO 4217 code the table keys on, or FALLBACK when the symbol names no currency in it.
     */
    public static function currencyCode(string $symbol, string $countryIso): string
    {
        $normalized = preg_replace('/\s+/u', '', mb_strtoupper(trim($symbol)));
        if (isset(self::SHARED_SYMBOLS[$normalized])) {
            return self::SHARED_SYMBOLS[$normalized][$countryIso] ?? self::SHARED_SYMBOLS[$normalized]['*'];
        }
        if (preg_match('/^\$?([A-Z]{3})\$?$/D', $normalized, $match) === 1 && isset(self::TABLE[$match[1]])) {
            return $match[1];
        }

        return self::SYMBOLS[$normalized] ?? self::FALLBACK;
    }

    /**
     * @return array{coins: list<float>, bills: list<int>, decimals: int}
     */
    public static function forCurrency(string $code): array
    {
        $code = isset(self::TABLE[$code]) ? $code : self::FALLBACK;

        return self::TABLE[$code] + ['decimals' => in_array($code, self::ZERO_DECIMAL, true) ? 0 : 2];
    }
}
