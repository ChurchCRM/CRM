<?php

declare(strict_types=1);

use ChurchCRM\Utils\CustomFieldUtils;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

const NUMBER = 8;
const PERSON_FROM_GROUP = 9;
const DROP_DOWN = 12;

Assert::same('0', CustomFieldUtils::toColumnValue(NUMBER, '0'), 'a Number field keeps zero');
Assert::same('-3', CustomFieldUtils::toColumnValue(NUMBER, '-3'), 'a Number field keeps a negative number');
Assert::same('42', CustomFieldUtils::toColumnValue(NUMBER, ' 42 '), 'a Number field trims its value');
Assert::null(CustomFieldUtils::toColumnValue(NUMBER, ''), 'an empty Number field stores NULL');
Assert::null(CustomFieldUtils::toColumnValue(NUMBER, 'abc'), 'a non-integer Number value stores NULL');

Assert::null(CustomFieldUtils::toColumnValue(PERSON_FROM_GROUP, '0'), 'zero means no person chosen');
Assert::null(CustomFieldUtils::toColumnValue(DROP_DOWN, '0'), 'zero means no list option chosen');
Assert::same('7', CustomFieldUtils::toColumnValue(DROP_DOWN, '7'), 'a chosen option is kept');
