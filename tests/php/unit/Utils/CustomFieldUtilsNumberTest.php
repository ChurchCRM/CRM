<?php

declare(strict_types=1);

use ChurchCRM\Utils\CustomFieldUtils;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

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
