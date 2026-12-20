<?php

declare(strict_types=1);

use ChurchCRM\Service\GiverSearchService;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

Assert::true(GiverSearchService::personNameMatches('Jane', 'Doe', 'Jan'));
Assert::true(GiverSearchService::personNameMatches('Jane', 'Doe', 'Doe'));
Assert::true(GiverSearchService::personNameMatches('Jane', 'Doe', 'Jane Doe'), 'a full name still matches first and last together');
Assert::true(GiverSearchService::personNameMatches('Jane', 'Doe', 'ne Do'));
Assert::false(GiverSearchService::personNameMatches('Jane', 'Doe', 'Smith'));
Assert::true(GiverSearchService::personNameMatches('Ann', 'Lee', 'A_n'), 'an underscore stays a single-character wildcard');
Assert::true(GiverSearchService::personNameMatches('Ann', 'Lee', 'A%'), 'a percent sign stays a wildcard');
Assert::false(GiverSearchService::personNameMatches('Bob', 'Lee', 'A_n'));
