<?php

declare(strict_types=1);

use ChurchCRM\dto\LocaleInfo;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\CustomFieldUtils;
use ChurchCRM\Utils\InputUtils;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

SystemURLs::init('', ['https://crm.example.org'], APP_ROOT);
SystemConfig::init();

$normalized = LocaleInfo::normalizeLocaleStrings([
    'mon_thousands_sep' => "\xA0",
    'mon_decimal_point' => ',',
    'thousands_sep' => "\xA0",
    'currency_symbol' => "\xA4",
    'mon_grouping' => [3],
]);

Assert::same("\u{00A0}", $normalized['mon_thousands_sep']);
Assert::same(',', $normalized['mon_decimal_point']);
Assert::same("\u{00A0}", $normalized['thousands_sep']);
Assert::same("\u{00A4}", $normalized['currency_symbol']);
Assert::same([3], $normalized['mon_grouping']);

// Simulate a host with only an ISO-8859-1 locale (e.g. bare fr_FR) where localeconv() returns raw 0xA0 NBSP.
$GLOBALS['aLocaleInfo'] = [
    'mon_thousands_sep' => "\xA0",
    'mon_decimal_point' => ',',
    'thousands_sep' => "\xA0",
    'mon_grouping' => [3],
];

$formats = CustomFieldUtils::wizardFormats();
Assert::same("\u{00A0}", $formats['thousandsSeparator']);
Assert::same(',', $formats['decimalPoint']);

$encoded = InputUtils::jsonEncodeForScript($formats);
Assert::contains("\u{00A0}", $encoded);
Assert::same("\u{00A0}", json_decode($encoded, true, 512, JSON_THROW_ON_ERROR)['thousandsSeparator']);

$errors = [];
$moneyInput = "1\u{00A0}234,50";
Assert::true(CustomFieldUtils::validate(10, $moneyInput, 'c1', $errors));
Assert::same('', $errors['c1']);
Assert::same('1234.50', CustomFieldUtils::toColumnValue(10, $moneyInput));

$numberInput = "1\u{00A0}234";
Assert::true(CustomFieldUtils::validate(8, $numberInput, 'c2', $errors));
Assert::same('', $errors['c2']);
Assert::same('1234', $numberInput);
