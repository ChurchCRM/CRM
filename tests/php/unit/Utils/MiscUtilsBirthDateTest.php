<?php

declare(strict_types=1);

use ChurchCRM\Utils\MiscUtils;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

// A missing birth month/day is "no birth date to show", not an error:
// formatBirthDate() declares a string return, so this must be '' rather
// than a TypeError from returning false.
Assert::same('', MiscUtils::formatBirthDate(2020, null, null), 'no month or day shows no birth date');
Assert::same('', MiscUtils::formatBirthDate(2020, '5', null), 'no day shows no birth date');
Assert::same('', MiscUtils::formatBirthDate(2020, null, '1'), 'no month shows no birth date');
Assert::same('', MiscUtils::formatBirthDate(null, '0', '0'), 'zero month/day shows no birth date');
