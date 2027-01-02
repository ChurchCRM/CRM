<?php

declare(strict_types=1);

use ChurchCRM\Utils\MiscUtils;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

Assert::same('+447700900123', MiscUtils::formatPhoneForTel('+44 7700 900123'));
Assert::same('+447700900124', MiscUtils::formatPhoneForTel(' +44 (7700) 900-124 '));
Assert::same('07700900125', MiscUtils::formatPhoneForTel('07700 900125'));
Assert::same('442079460123', MiscUtils::formatPhoneForTel('44+20 7946 0123'));
Assert::same('+442079460123', MiscUtils::formatPhoneForTel('++44.20.7946.0123'));
Assert::same('0', MiscUtils::formatPhoneForTel('0'));

foreach ([null, '', ' ', '+', '()-.'] as $phone) {
    Assert::same('', MiscUtils::formatPhoneForTel($phone));
}
