<?php

declare(strict_types=1);

use ChurchCRM\Service\ImportBatchService;
use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';

// Small report passes through unchanged.
$small = [
    'rows' => 2,
    'expected' => ['people' => 2, 'families' => 1],
    'unusedValues' => [
        ['row' => 2, 'who' => 'Ada Lovelace', 'field' => 'Envelope', 'value' => '7B', 'reason' => 'Not a valid envelope number'],
    ],
    'unusedValuesTotal' => 1,
];
$smallJson = ImportBatchService::encodeReport($small);
Assert::true(strlen($smallJson) <= ImportBatchService::MAX_REPORT_BYTES);
$smallDecoded = json_decode($smallJson, true, flags: JSON_THROW_ON_ERROR);
Assert::same(1, count($smallDecoded['unusedValues']));
Assert::same(1, $smallDecoded['unusedValuesTotal']);

// 200 entries with 120 multibyte characters each would overflow a 65,535-byte TEXT column if unbounded.
$longVal = str_repeat('é', 120);
$longName = str_repeat('É', 60);
$items = [];
for ($i = 1; $i <= 200; $i++) {
    $items[] = [
        'row' => $i + 1,
        'who' => $longName . ' ' . $i,
        'field' => 'Classification',
        'value' => $longVal,
        'reason' => 'Did not match any classification in ChurchCRM',
    ];
}
$large = [
    'rows' => 200,
    'expected' => ['people' => 200, 'families' => 200],
    'unusedValues' => $items,
    'unusedValuesTotal' => 200,
];
$largeJson = ImportBatchService::encodeReport($large);
Assert::true(strlen($largeJson) <= ImportBatchService::MAX_REPORT_BYTES);
Assert::true(strlen($largeJson) <= 65535);
$largeDecoded = json_decode($largeJson, true, flags: JSON_THROW_ON_ERROR);
Assert::same(200, $largeDecoded['unusedValuesTotal']);
Assert::true(count($largeDecoded['unusedValues']) > 0);
Assert::true(count($largeDecoded['unusedValues']) < 200);
Assert::same($items[0], $largeDecoded['unusedValues'][0]);

// More rejected cells than the 200-entry stored cap (#13768): the true total
// survives even when the byte budget trims the stored subset below the cap.
$overCapItems = [];
for ($i = 1; $i <= 250; $i++) {
    $overCapItems[] = [
        'row' => $i + 1,
        'who' => $longName . ' ' . $i,
        'field' => 'Classification',
        'value' => $longVal,
        'reason' => 'Did not match any classification in ChurchCRM',
    ];
}
$overCap = [
    'rows' => 250,
    'expected' => ['people' => 250, 'families' => 250],
    'unusedValues' => $overCapItems,
    'unusedValuesTotal' => 250,
];
$overCapJson = ImportBatchService::encodeReport($overCap);
Assert::true(strlen($overCapJson) <= ImportBatchService::MAX_REPORT_BYTES);
$overCapDecoded = json_decode($overCapJson, true, flags: JSON_THROW_ON_ERROR);
Assert::same(250, $overCapDecoded['unusedValuesTotal']);
Assert::true(count($overCapDecoded['unusedValues']) > 0);
Assert::true(count($overCapDecoded['unusedValues']) < 200);
Assert::same($overCapItems[0], $overCapDecoded['unusedValues'][0]);

// Tight budget that cannot fit even one entry still preserves unusedValuesTotal and valid JSON.
$tinyJson = ImportBatchService::encodeReport($large, 250);
Assert::true(strlen($tinyJson) <= 250);
$tinyDecoded = json_decode($tinyJson, true, flags: JSON_THROW_ON_ERROR);
Assert::same([], $tinyDecoded['unusedValues']);
Assert::same(200, $tinyDecoded['unusedValuesTotal']);
