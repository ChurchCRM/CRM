<?php

declare(strict_types=1);

use ChurchCRM\Service\DemoDataService;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

Assert::null(DemoDataService::uniqueProperty([]), 'a removed starter property is skipped');
Assert::same('starter', DemoDataService::uniqueProperty(['starter']), 'a single match is used');
Assert::null(
    DemoDataService::uniqueProperty(['starter', 'custom']),
    'two properties sharing a name are ambiguous, so no sample value is written',
);
