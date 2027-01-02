<?php

declare(strict_types=1);

use ChurchCRM\Service\FinanceImportService;
use Tester\Assert;

require dirname(__DIR__, 3) . '/bootstrap.php';

$preview = static fn (array $included, array $matches = [], array $skipped = [], int $cents = 10000, int $fiscalYearId = 2022): array => [
    'matched' => 2,
    'unmatched' => 0,
    'imported' => count($included),
    'included' => $included,
    'matches' => $matches,
    'skipped' => $skipped,
    'byFund' => ['Payment' => ['id:1' => ['label' => 'General Fund', 'count' => count($included), 'cents' => $cents]]],
    'byFiscalYear' => ['Payment' => [$fiscalYearId => ['label' => (string) $fiscalYearId, 'count' => count($included), 'cents' => $cents]]],
];
$duplicate = ['reason' => 'duplicate', 'record' => 0, 'payments' => [9], 'check' => null];

// Saving exactly what was approved needs no fresh confirmation.
Assert::null(FinanceImportService::previewDifference($preview([2, 3]), $preview([2, 3])));

// A snapshot without an included list cannot be compared.
Assert::null(FinanceImportService::previewDifference(['matched' => 2], $preview([2])));

// A matching gift recorded between preview and commit drops a record and its total.
$difference = FinanceImportService::previewDifference(
    $preview([2, 3]),
    $preview([3], [2 => $duplicate], [2 => 'duplicate'], 4000),
);
Assert::same([2], $difference['records']);
Assert::same(2, $difference['approvedCount']);
Assert::same(1, $difference['currentCount']);
Assert::same(10000, $difference['approvedCents']);
Assert::same(4000, $difference['currentCents']);

// The same count and total with a different match identity is still a change.
$difference = FinanceImportService::previewDifference(
    $preview([3], [2 => $duplicate], [2 => 'duplicate']),
    $preview([3], [2 => [...$duplicate, 'payments' => [10]]], [2 => 'duplicate']),
);
Assert::same([2], $difference['records']);
Assert::same(1, $difference['approvedCount']);
Assert::same(1, $difference['currentCount']);

// A total change alone is a change.
$difference = FinanceImportService::previewDifference($preview([2], cents: 5000), $preview([2], cents: 4500));
Assert::same([], $difference['records']);
Assert::same(5000, $difference['approvedCents']);
Assert::same(4500, $difference['currentCents']);

// Only the fiscal-year allocation moves (start month changed between preview and commit):
// same records, count and grand total, still a change.
$difference = FinanceImportService::previewDifference(
    $preview([2], cents: 5000, fiscalYearId: 2022),
    $preview([2], cents: 5000, fiscalYearId: 2023),
);
Assert::same([], $difference['records']);
Assert::same(1, $difference['approvedCount']);
Assert::same(1, $difference['currentCount']);
Assert::same(5000, $difference['approvedCents']);
Assert::same(5000, $difference['currentCents']);
Assert::true($difference['fiscalYearChanged']);
