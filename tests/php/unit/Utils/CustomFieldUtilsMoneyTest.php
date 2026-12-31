<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\CustomFieldUtils;
use ChurchCRM\Utils\InputUtils;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

SystemURLs::init('', ['https://crm.example.org'], APP_ROOT);
SystemConfig::init();

const MONEY = 10;

function storeMoney(string $thousands, string $decimal, string $typed, array $grouping = [3]): ?string
{
    $GLOBALS['aLocaleInfo'] = ['mon_thousands_sep' => $thousands, 'mon_decimal_point' => $decimal, 'mon_grouping' => $grouping];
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

// Hindi and Indian English: three digits on the right, then groups of two.
Assert::same('1234567.89', storeMoney(',', '.', '12,34,567.89', [3, 2]));
Assert::same('123456', storeMoney(',', '.', '1,23,456', [3, 2]));
Assert::same('-99999999.99', storeMoney(',', '.', '-9,99,99,999.99', [3, 2]));
Assert::same('1234.50', storeMoney(',', '.', '1,234.50', [3, 2]));
Assert::same('1234567.89', storeMoney(',', '.', '1,234,567.89', [3, 2]), 'groups of three still work');

foreach (['1.23,45', '1.234,5,0', '1,234.50', '12,501', 'abc'] as $invalid) {
    $GLOBALS['aLocaleInfo'] = ['mon_thousands_sep' => '.', 'mon_decimal_point' => ','];
    $errors = [];
    Assert::false(CustomFieldUtils::validate(MONEY, $invalid, 'c1', $errors));
    Assert::same('Invalid Number', $errors['c1']);
}

foreach ([['12,34,567.89', [3]], ['12,34,56', [3, 2]], ['123,45,678', [3, 2]], ['1,2,345', [3, 2]], ['12,,345', [3, 2]]] as [$invalid, $grouping]) {
    $GLOBALS['aLocaleInfo'] = ['mon_thousands_sep' => ',', 'mon_decimal_point' => '.', 'mon_grouping' => $grouping];
    $errors = [];
    Assert::false(CustomFieldUtils::validate(MONEY, $invalid, 'c1', $errors), $invalid);
    Assert::same('Invalid Number', $errors['c1']);
}

// An amount that parses but is past DECIMAL(10,2) names the range, in the church currency format.
foreach (['100.000.000,00', '-100.000.000,00'] as $tooLarge) {
    $GLOBALS['aLocaleInfo'] = ['mon_thousands_sep' => '.', 'mon_decimal_point' => ','];
    $errors = [];
    Assert::false(CustomFieldUtils::validate(MONEY, $tooLarge, 'c1', $errors));
    Assert::same("Each amount must be between $\u{00A0}-99,999,999.99 and $\u{00A0}99,999,999.99.", $errors['c1'], $tooLarge);
}

// ISO-8859-1 locales return raw 0xA0 for non-breaking space; normalize to UTF-8 for parsing and JSON config.
Assert::same('1234.50', storeMoney("\xA0", ',', "1\u{00A0}234,50"));

$GLOBALS['aLocaleInfo'] = ['thousands_sep' => "\xA0", 'mon_thousands_sep' => "\xA0", 'mon_decimal_point' => ',', 'mon_grouping' => [3]];
$errors = [];
$intInput = "1\u{00A0}234";
Assert::true(CustomFieldUtils::validate(8, $intInput, 'c1', $errors));
Assert::same('1234', $intInput);

$wizardFormats = CustomFieldUtils::wizardFormats();
Assert::same("\u{00A0}", $wizardFormats['thousandsSeparator']);
Assert::type('string', InputUtils::jsonEncodeForScript($wizardFormats));
