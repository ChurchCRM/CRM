<?php

declare(strict_types=1);

use ChurchCRM\Utils\TablePageSize;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

foreach (['5' => 5, '05' => 5, '30' => 30, '250' => 250, '-1' => -1] as $saved => $expected) {
    Assert::same($expected, TablePageSize::normalize((string) $saved), "saved {$saved}");
}

foreach (['', '0', '00', '-0', '-2', 'abc', '10000', null] as $saved) {
    Assert::same(10, TablePageSize::normalize($saved), 'invalid ' . var_export($saved, true));
}
