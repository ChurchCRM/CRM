<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\CustomFieldUtils;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

SystemURLs::init('', ['https://crm.example.org'], APP_ROOT);
SystemConfig::init();

const NUMBER = 8;

function validateNumber(string $separator, string $typed): array
{
    $GLOBALS['aLocaleInfo'] = ['thousands_sep' => $separator];
    $errors = [];
    $valid = CustomFieldUtils::validate(NUMBER, $typed, 'c1', $errors);

    return [$valid, $typed, $errors['c1']];
}

// Spanish, German and Italian group thousands with a dot (#12588).
Assert::same([true, '51966', ''], validateNumber('.', '51966'), 'plain digits are a number when the separator is a dot');
Assert::same([true, '5', ''], validateNumber('.', '5'), 'one digit is a number when the separator is a dot');
Assert::same([true, '1234567', ''], validateNumber('.', '1.234.567'), 'the dot separator is removed');
Assert::same([true, '-42', ''], validateNumber('.', '-42'), 'a negative number keeps its sign');

Assert::same([true, '1234567', ''], validateNumber(',', '1,234,567'), 'the comma separator is removed');
Assert::same([true, '51966', ''], validateNumber('', '51966'), 'a locale without a separator leaves the digits alone');
Assert::same([true, '1234', ''], validateNumber('/', '1/234'), 'a separator that is a regex delimiter is removed');

Assert::same([false, 'abc', 'Invalid Number'], validateNumber('.', 'abc'), 'letters are still refused');
Assert::false(validateNumber('.', '2.147.483.648')[0], 'a number past the integer range is still refused');
Assert::same([true, '', ''], validateNumber('.', ''), 'an empty field is valid');

// A Money field is stored in DECIMAL(10,2), which holds at most 99999999.99.
function validateMoney(string $typed): bool
{
    $GLOBALS['aLocaleInfo'] = ['thousands_sep' => '', 'mon_thousands_sep' => ''];
    $errors = [];

    return CustomFieldUtils::validate(10, $typed, 'c1', $errors);
}

Assert::true(validateMoney('99999999.99'), 'the largest amount the column holds is valid');
Assert::false(validateMoney('100000000.00'), 'an amount past DECIMAL(10,2) is refused before the person is saved');
Assert::false(validateMoney('999999999.99'), 'the old limit is refused');
Assert::true(validateMoney('-99999999.99'), 'the most negative amount the column holds is valid');
Assert::false(validateMoney('-100000000'), 'a negative amount past DECIMAL(10,2) is refused');

$errors = [];
$typed = '100000000';
CustomFieldUtils::validate(10, $typed, 'c1', $errors);
Assert::same("Each amount must be between $\u{00A0}-99,999,999.99 and $\u{00A0}99,999,999.99.", $errors['c1'], 'the error names the range the column holds, in the church currency format');

// A value that passes is stored as that number; anything else is refused (#12867).
function storeNumber(string $separator, string $typed): array
{
    [$valid, $data, $error] = validateNumber($separator, $typed);

    return [$valid, $valid ? CustomFieldUtils::toColumnValue(NUMBER, $data) : null, $error];
}

Assert::same([true, '0', ''], storeNumber('.', '0'), 'zero is stored as zero');
Assert::same([true, '42', ''], storeNumber(',', '0042'), 'leading zeros are dropped, not the number');
Assert::same([true, '-42', ''], storeNumber('.', '-42'), 'a negative number is stored with its sign');
Assert::same([true, '1234567890', ''], storeNumber('.', '1.234.567.890'), 'a grouped 10-digit number is stored in full');
Assert::same([true, '15', ''], storeNumber('', ' 15 '), 'spaces around the number are ignored');
Assert::same([true, null, ''], storeNumber('.', ''), 'an empty field stores nothing');

foreach ([['.', '1.5'], [',', '1,5'], [',', '1.5'], ['', '1.5'], ['.', '1e3'], [',', '1e3'], ['.', '12.34'], [',', '1,23,456'], ['.', '-'], ['.', '+5'], ['.', '0x1A']] as [$separator, $typed]) {
    Assert::same([false, null, 'Invalid Number'], storeNumber($separator, $typed), "'$typed' with separator '$separator' is refused");
}

Assert::same(null, CustomFieldUtils::toColumnValue(9, '0'), 'a Person from Group field still treats 0 as no person');
Assert::same(null, CustomFieldUtils::toColumnValue(12, '0'), 'a drop-down still treats 0 as no choice');
Assert::contains('maxlength="14"', (function (): string {
    ob_start();
    CustomFieldUtils::renderForm(NUMBER, 'c1', '', null, false);

    return (string) ob_get_clean();
})(), 'the input fits a grouped 10-digit number with its sign');
