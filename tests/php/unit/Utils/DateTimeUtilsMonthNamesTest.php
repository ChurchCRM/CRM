<?php

declare(strict_types=1);

use ChurchCRM\Utils\DateTimeUtils;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$date = new DateTimeImmutable('2013-09-09');

Assert::same('9 September 2013', DateTimeUtils::formatWithMonthNames($date, 'j F Y'));
Assert::same('Sep 09', DateTimeUtils::formatWithMonthNames($date, 'M d'));
Assert::same('09/09/2013', DateTimeUtils::formatWithMonthNames($date, 'm/d/Y'));
Assert::same('F M 9', DateTimeUtils::formatWithMonthNames($date, '\F \M j'), 'escaped letters stay literal');
Assert::same('\September', DateTimeUtils::formatWithMonthNames($date, '\\\\F'), 'an escaped backslash does not escape the month');
