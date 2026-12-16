<?php

declare(strict_types=1);

use ChurchCRM\Service\ImportBatchService;
use League\Csv\Reader;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$details = ImportBatchService::explain([
    'noName' => 12,
    'ambiguousPerson' => [5, 3, 5, 0],
    'notAReason' => [2],
    'unavailablePerson' => [],
    'existingPerson' => '4',
]);

Assert::same([
    'noName' => ['label' => 'Rows with no first or last name', 'count' => 12, 'rows' => []],
    'ambiguousPerson' => ['label' => 'Rows that matched more than one person in ChurchCRM', 'count' => 2, 'rows' => [3, 5]],
    'existingPerson' => ['label' => 'Rows for a person already in ChurchCRM or earlier in the file', 'count' => 4, 'rows' => []],
], $details);

Assert::same([], ImportBatchService::listedSkipLines([], [4 => true]));
Assert::same([3, 5], ImportBatchService::listedSkipLines([5, 3, 5, 0], [3 => true, 5 => true]));
Assert::same(2, ImportBatchService::listedSkipLines([3, 4], [4 => true]));
Assert::same(1, ImportBatchService::listedSkipLines([3], []));

Assert::null(ImportBatchService::skippedCsv([]));
Assert::null(ImportBatchService::skippedCsv(['skippedRows' => ['header' => ['FirstName'], 'rows' => []]]));
Assert::null(ImportBatchService::skippedCsv(['skippedRows' => ['header' => ['FirstName'], 'rows' => [2 => 'not-a-row']]]));

$csv = ImportBatchService::skippedCsv([
    'skippedRows' => [
        'header' => ['FirstName', 'LastName', 'Email'],
        'rows' => [
            4 => ['NoLast', '', 'nolast@example.com'],
            3 => ['', 'Smith, Jr.', '=hidden'],
        ],
    ],
]);

$parsed = Reader::fromString($csv);
$parsed->setHeaderOffset(0);
Assert::same(['', 'Smith, Jr.', "\t=hidden"], array_values($parsed->nth(0)));
Assert::same(['NoLast', '', 'nolast@example.com'], array_values($parsed->nth(1)));
