<?php

declare(strict_types=1);

use ChurchCRM\Service\ImportPersonMatcher;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

// The constructor reads people from the database; an unmatched ID needs none.
$matcher = (new ReflectionClass(ImportPersonMatcher::class))->newInstanceWithoutConstructor();
$row = ['ExternalPersonID' => 'unknown', 'FirstName' => '', 'LastName' => 'Smith'];

Assert::same($row, $matcher->withSavedName($row), 'an unmatched External Person ID leaves the row as it is');

Assert::true(
    $matcher->lacksName(['ExternalPersonID' => 'unknown', 'FirstName' => '', 'LastName' => 'Smith']),
    'an unmatched External Person ID with a blank name still lacks a name'
);
Assert::true(
    $matcher->lacksName(['FirstName' => '', 'LastName' => '']),
    'a row without an External Person ID and with blank names lacks a name'
);

// A matched saved person may leave the CSV name cells blank.
$ids = new ReflectionProperty(ImportPersonMatcher::class, 'ids');
$ids->setValue($matcher, ['saved-1' => 42]);
$savedNameParts = new ReflectionProperty(ImportPersonMatcher::class, 'savedNameParts');
$savedNameParts->setValue($matcher, [42 => ['Ada', 'Lovelace']]);
Assert::false(
    $matcher->lacksName(['ExternalPersonID' => 'saved-1', 'FirstName' => '', 'LastName' => '']),
    'a matched saved person with blank CSV name cells does not lack a name'
);
