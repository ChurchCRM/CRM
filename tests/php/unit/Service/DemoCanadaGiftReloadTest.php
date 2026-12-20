<?php

declare(strict_types=1);

use ChurchCRM\Service\DemoCanadaService;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$legacy = DemoCanadaService::legacyGiftGroupKey(900001, 2025, 4);
$current = DemoCanadaService::giftGroupKey('CA-F-001', 2025, 4);
Assert::notSame($legacy, $current);
Assert::same($legacy, DemoCanadaService::legacyGiftGroupKey(900001, 2025, 4));

Assert::true(
    DemoCanadaService::canadaGiftAlreadyRecorded([12], 12),
    'a legacy envelope-number group owned by this family counts as already recorded',
);
Assert::false(
    DemoCanadaService::canadaGiftAlreadyRecorded([12], 44),
    'gifts stored for a former family do not complete a newly created fixture family',
);
Assert::false(DemoCanadaService::canadaGiftAlreadyRecorded([], 12));
Assert::true(DemoCanadaService::canadaGiftAlreadyRecorded([12, 44], 44));
