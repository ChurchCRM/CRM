<?php

declare(strict_types=1);

use ChurchCRM\Service\DemoCanadaService;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$legacy = DemoCanadaService::legacyGiftGroupKey(900001, 2025, 4);
$previous = DemoCanadaService::previousGiftGroupKey('CA-F-001', 2025, 4);
$current = DemoCanadaService::giftGroupKey('CA-F-001', 12, 2025, 4);
$successor = DemoCanadaService::giftGroupKey('CA-F-001', 44, 2025, 4);

Assert::notSame($legacy, $current);
Assert::notSame($previous, $current);
Assert::notSame($current, $successor, 'a successor family gets its own monthly group key');
Assert::same($current, DemoCanadaService::giftGroupKey('CA-F-001', 12, 2025, 4));

Assert::true(
    DemoCanadaService::canadaMonthAlreadyLoaded(false, false, true),
    'a legacy envelope-number group owned by this family counts as already loaded without rewriting it',
);
Assert::true(DemoCanadaService::canadaMonthAlreadyLoaded(false, true, false));
Assert::true(DemoCanadaService::canadaMonthAlreadyLoaded(true, false, false));
Assert::false(
    DemoCanadaService::canadaMonthAlreadyLoaded(false, false, false),
    'a new family still receives its gifts when only a former family owns the old key',
);

Assert::true(DemoCanadaService::canadaGiftAlreadyRecorded([12], 12));
Assert::false(
    DemoCanadaService::canadaGiftAlreadyRecorded([12], 44),
    'gifts stored for a former family do not complete a newly created fixture family',
);
Assert::false(DemoCanadaService::canadaGiftAlreadyRecorded([], 12));
