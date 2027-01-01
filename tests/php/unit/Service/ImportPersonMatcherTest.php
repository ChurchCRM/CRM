<?php

declare(strict_types=1);

use ChurchCRM\Service\ImportPersonMatcher;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

// The constructor reads people from the database; an unmatched ID needs none.
$matcher = (new ReflectionClass(ImportPersonMatcher::class))->newInstanceWithoutConstructor();
$row = ['ExternalPersonID' => 'unknown', 'FirstName' => '', 'LastName' => 'Smith'];

Assert::same($row, $matcher->withSavedName($row), 'an unmatched External Person ID leaves the row as it is');
