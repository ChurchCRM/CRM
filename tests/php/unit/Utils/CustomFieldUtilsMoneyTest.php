<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\CustomFieldUtils;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

SystemURLs::init('', ['https://crm.example.org'], APP_ROOT);
SystemConfig::init();

const MONEY = 10;

function storeMoney(string $thousands, string $decimal, string $typed): ?string
{
    $GLOBALS['aLocaleInfo'] = ['mon_thousands_sep' => $thousands, 'mon_decimal_point' => $decimal];
    $errors = [];
    Assert::true(CustomFieldUtils::validate(MONEY, $typed, 'c1', $errors));
    Assert::same('', $errors['c1']);

    return CustomFieldUtils::toColumnValue(MONEY, $typed);
}

Assert::same('12.50', storeMoney('.', ',', '12,50'));
Assert::same('1234.50', storeMoney('.', ',', '1.234,50'));
Assert::same('1234', storeMoney('.', ',', '1.234'));
Assert::same('12.50', storeMoney('.', ',', '12.50'), 'a stored amount survives unchanged');
Assert::same('-99999999.99', storeMoney('.', ',', '-99.999.999,99'));
Assert::same('1234.50', storeMoney(',', '.', '1,234.50'));
Assert::same('12.50', storeMoney(',', '.', '12.50'));
Assert::same('0.00', storeMoney('', '', '0.00'));
Assert::same(null, storeMoney('.', ',', ''));

foreach (['1.23,45', '1.234,5,0', '1,234.50', '12,501', 'abc'] as $invalid) {
    $GLOBALS['aLocaleInfo'] = ['mon_thousands_sep' => '.', 'mon_decimal_point' => ','];
    $errors = [];
    Assert::false(CustomFieldUtils::validate(MONEY, $invalid, 'c1', $errors));
    Assert::same('Invalid Number', $errors['c1']);
}

// An amount that parses but is past DECIMAL(10,2) names the range, in the church currency format.
foreach (['100.000.000,00', '-100.000.000,00'] as $tooLarge) {
    $GLOBALS['aLocaleInfo'] = ['mon_thousands_sep' => '.', 'mon_decimal_point' => ','];
    $errors = [];
    Assert::false(CustomFieldUtils::validate(MONEY, $tooLarge, 'c1', $errors));
    Assert::same("Each amount must be between $\u{00A0}-99,999,999.99 and $\u{00A0}99,999,999.99.", $errors['c1'], $tooLarge);
}
