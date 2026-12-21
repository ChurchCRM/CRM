<?php

declare(strict_types=1);

use ChurchCRM\data\CashDenominations;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$cases = [
    ['$', 'US', 'USD'],
    ['$', '', 'USD'],
    ['$', 'CA', 'CAD'],
    ['$', 'AU', 'AUD'],
    ['$', 'NZ', 'NZD'],
    ['$', 'MX', 'USD'],
    ['US$', 'CA', 'USD'],
    ['CAD $', 'US', 'CAD'],
    ['$ CAD', '', 'CAD'],
    ['C$', '', 'CAD'],
    ['A$', '', 'AUD'],
    ['NZ$', '', 'NZD'],
    ['€', 'DE', 'EUR'],
    [' eur ', '', 'EUR'],
    ['£', 'GB', 'GBP'],
    ['CHF', 'CH', 'CHF'],
    ['R$', 'BR', 'BRL'],
    ['₹', 'IN', 'INR'],
    ['kr', 'SE', 'SEK'],
    ['kr.', 'DK', 'DKK'],
    ['KR', 'DK', 'DKK'],
    ['kr', 'NO', CashDenominations::FALLBACK],
    ['kr', '', CashDenominations::FALLBACK],
    ['SEK', 'US', 'SEK'],
    ['DKK', '', 'DKK'],
    ['NOK', 'NO', CashDenominations::FALLBACK],
    ['¥', 'JP', 'JPY'],
    ['¥', '', 'JPY'],
    ['¥', 'CN', CashDenominations::FALLBACK],
    ['JPY', '', 'JPY'],
    ['XYZ', '', CashDenominations::FALLBACK],
    ['', '', CashDenominations::FALLBACK],
];
foreach ($cases as [$symbol, $country, $code]) {
    Assert::same($code, CashDenominations::currencyCode($symbol, $country), "{$symbol} in {$country}");
}

Assert::same([0.01, 0.05, 0.10, 0.25, 0.50, 1.00], CashDenominations::forCurrency('USD')['coins']);
Assert::same([1, 2, 5, 10, 20, 50, 100], CashDenominations::forCurrency('USD')['bills']);
Assert::same(CashDenominations::forCurrency('USD'), CashDenominations::forCurrency(CashDenominations::FALLBACK));
Assert::same(CashDenominations::forCurrency('USD'), CashDenominations::forCurrency('XYZ'));
Assert::same(2, CashDenominations::forCurrency('USD')['decimals']);

$yen = CashDenominations::forCurrency('JPY');
Assert::same([1.00, 5.00, 10.00, 50.00, 100.00, 500.00], $yen['coins']);
Assert::same([1000, 2000, 5000, 10000], $yen['bills']);
Assert::same(0, $yen['decimals']);

Assert::same([1.00, 2.00, 5.00, 10.00], CashDenominations::forCurrency('SEK')['coins']);
Assert::same([20, 50, 100, 200, 500, 1000], CashDenominations::forCurrency('SEK')['bills']);
Assert::same([0.50, 1.00, 2.00, 5.00, 10.00, 20.00], CashDenominations::forCurrency('DKK')['coins']);
Assert::same([50, 100, 200, 500], CashDenominations::forCurrency('DKK')['bills']);

$euro = CashDenominations::forCurrency('EUR');
Assert::same([0.01, 0.02, 0.05, 0.10, 0.20, 0.50, 1.00, 2.00], $euro['coins']);
Assert::same([5, 10, 20, 50, 100, 200], $euro['bills']);
Assert::notContains(0.25, $euro['coins']);
Assert::notContains(1, $euro['bills']);

Assert::same([0.05, 0.10, 0.25, 0.50, 1.00, 2.00], CashDenominations::forCurrency('CAD')['coins']);
Assert::same([5, 10, 20, 50, 100], CashDenominations::forCurrency('CAD')['bills']);

foreach (['USD', 'CAD', 'AUD', 'NZD', 'EUR', 'GBP', 'CHF', 'BRL', 'INR', 'SEK', 'DKK', 'JPY'] as $code) {
    $set = CashDenominations::forCurrency($code);
    foreach (['coins', 'bills'] as $kind) {
        $sorted = $set[$kind];
        sort($sorted);
        Assert::same($sorted, $set[$kind], "{$code} {$kind} ascend");
        Assert::same(array_values(array_unique($set[$kind], SORT_REGULAR)), $set[$kind], "{$code} {$kind} unique");
    }
    Assert::true(max($set['coins']) < max($set['bills']), "{$code} coins below bills");
}
