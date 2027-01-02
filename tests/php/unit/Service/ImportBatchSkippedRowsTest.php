<?php

declare(strict_types=1);

use ChurchCRM\Service\ImportBatchService;
use ChurchCRM\Utils\CsvDelimiter;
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
$parsed->setEscape('');
Assert::same(['', 'Smith, Jr.', "\t=hidden"], array_values($parsed->nth(0)));
Assert::same(['NoLast', '', 'nolast@example.com'], array_values($parsed->nth(1)));

$quoted = 'text\\",=1+1,"';
$escaped = ImportBatchService::skippedCsv([
    'skippedRows' => [
        'header' => ['Note'],
        'rows' => [2 => [$quoted]],
    ],
]);
$quotedReader = Reader::fromString($escaped);
$quotedReader->setHeaderOffset(0);
$quotedReader->setEscape('');
Assert::same([$quoted], array_values($quotedReader->nth(0)));
Assert::same(1, count($quotedReader->nth(0)));

$surname = 'Smith\\" Jr';
$downloaded = ImportBatchService::skippedCsv([
    'skippedRows' => [
        'header' => ['LastName'],
        'rows' => [2 => [$surname], 3 => [$quoted]],
    ],
]);
$path = tempnam(sys_get_temp_dir(), 'csv-skipped-round-trip-');
try {
    file_put_contents($path, str_replace("\n", "\r\n", $downloaded));
    $uploaded = CsvDelimiter::reader($path)->setHeaderOffset(0);
    $rows = iterator_to_array($uploaded->getRecords());
    Assert::same([$surname, $quoted], array_column($rows, 'LastName'));
    unset($uploaded);
} finally {
    unlink($path);
}

// Formula neutralization must not turn distinct input headings into duplicate CSV headers.
$colliding = ImportBatchService::skippedCsv([
    'skippedRows' => [
        'header' => ['=Note', "\t=Note", 'Email'],
        'rows' => [2 => ['first', 'second', 'a@example.com']],
    ],
]);
$collidingReader = Reader::fromString($colliding);
$collidingReader->setHeaderOffset(0);
$collidingReader->setEscape('');
Assert::same(["\t=Note", "\t=Note (2)", 'Email'], $collidingReader->getHeader());

// Oversized skippedRows payloads are dropped so the batch report never exceeds column capacity.
$oversized = [
    'rows' => 10,
    'skipped' => ['noName' => [2, 3]],
    'skippedRows' => [
        'header' => ['Note'],
        'rows' => [2 => [str_repeat('x', 2000)]],
    ],
];
$bounded = json_decode(ImportBatchService::encodeReport($oversized, 500), true, flags: JSON_THROW_ON_ERROR);
Assert::false(isset($bounded['skippedRows']));
Assert::same([2, 3], $bounded['skipped']['noName']);

// If skipped row-number lists still exceed column capacity after dropping skippedRows,
// collapse them to integer counts so the report fits without rolling back the import.
$manySkipped = [
    'rows' => 200,
    'skipped' => ['noName' => range(2, 151)],
    'unusedValues' => [['line' => 2, 'name' => 'Ada', 'field' => 'Email', 'value' => 'bad', 'problem' => 'invalid']],
    'unusedValuesTotal' => 1,
    'skippedRows' => [
        'header' => ['Note'],
        'rows' => [2 => [str_repeat('x', 2000)]],
    ],
];
$collapsedJson = ImportBatchService::encodeReport($manySkipped, 300);
Assert::true(strlen($collapsedJson) <= 300);
$collapsed = json_decode($collapsedJson, true, flags: JSON_THROW_ON_ERROR);
Assert::false(isset($collapsed['skippedRows']));
Assert::same(150, $collapsed['skipped']['noName']);
Assert::same(1, count($collapsed['unusedValues']));

// A TEXT-sized column still has to store the report when the skip list itself is too large and unusedValues is empty.
$listsOnly = [
    'rows' => 4000,
    'skipped' => ['noName' => range(2, 4000)],
];
$listsJson = ImportBatchService::encodeReport($listsOnly, 300);
Assert::true(strlen($listsJson) <= 300);
$lists = json_decode($listsJson, true, flags: JSON_THROW_ON_ERROR);
Assert::same(3999, $lists['skipped']['noName']);

// MEDIUMTEXT is size 16777215 on the generated table map, so reports may use the larger limit.
$reportLimit = new ReflectionMethod(ImportBatchService::class, 'reportMaxBytes');
Assert::same(ImportBatchService::MAX_MEDIUMTEXT_REPORT_BYTES, $reportLimit->invoke(null));
$tableMap = new ChurchCRM\model\ChurchCRM\Map\ImportBatchTableMap();
$tableMap->initialize();
Assert::same(16777215, $tableMap->getColumn('report')->getSize());
Assert::false(method_exists($tableMap->getColumn('report'), 'isLazyLoad'));
Propel\Runtime\Propel::getServiceContainer()->initDatabaseMaps([
    'default' => [ChurchCRM\model\ChurchCRM\Map\ImportBatchTableMap::class],
]);
$select = new Propel\Runtime\ActiveQuery\Criteria();
ChurchCRM\model\ChurchCRM\Map\ImportBatchTableMap::addSelectColumns($select);
Assert::false(in_array(ChurchCRM\model\ChurchCRM\Map\ImportBatchTableMap::COL_REPORT, $select->getSelectColumns(), true));
$getReport = new ReflectionMethod(ChurchCRM\model\ChurchCRM\ImportBatch::class, 'getReport');
Assert::same('con', $getReport->getParameters()[0]->getName());
$batch = new ChurchCRM\model\ChurchCRM\ImportBatch();
$batch->setReport('{"rows":1}');
Assert::same('{"rows":1}', $batch->getReport());
$reportLoaded = new ReflectionProperty(ChurchCRM\model\ChurchCRM\ImportBatch::class, 'report_is_loaded');
Assert::true($reportLoaded->getValue($batch));

$wide = [
    'rows' => 10,
    'skipped' => ['noName' => [2]],
    'skippedRows' => [
        'header' => ['Note'],
        'rows' => [2 => [str_repeat('x', 70000)]],
    ],
];
$wideJson = ImportBatchService::encodeReport($wide, ImportBatchService::MAX_MEDIUMTEXT_REPORT_BYTES);
Assert::true(strlen($wideJson) > ImportBatchService::MAX_REPORT_BYTES);
Assert::true(strlen($wideJson) <= ImportBatchService::MAX_MEDIUMTEXT_REPORT_BYTES);
$wideReport = json_decode($wideJson, true, flags: JSON_THROW_ON_ERROR);
Assert::true(isset($wideReport['skippedRows']));

$textJson = ImportBatchService::encodeReport($wide, ImportBatchService::MAX_REPORT_BYTES);
Assert::true(strlen($textJson) <= ImportBatchService::MAX_REPORT_BYTES);
$textReport = json_decode($textJson, true, flags: JSON_THROW_ON_ERROR);
Assert::false(isset($textReport['skippedRows']));
Assert::same([2], $textReport['skipped']['noName']);

$tooLong = new PDOException('SQLSTATE[22001]: String data, right truncated: 1406 Data too long for column \'report\'');
$tooLong->errorInfo = ['22001', 1406, 'Data too long for column \'report\''];
$wrapped = new Propel\Runtime\Exception\PropelException('Unable to save', 0, $tooLong);
$reportTooLong = new ReflectionMethod(ImportBatchService::class, 'reportTooLong');
Assert::true($reportTooLong->invoke(null, $wrapped));
Assert::false($reportTooLong->invoke(null, new RuntimeException('connection lost')));
Assert::true(method_exists(ChurchCRM\model\ChurchCRM\ImportBatchQuery::class, 'doUpdate'));
Assert::true(method_exists(Propel\Runtime\Map\ColumnMap::class, 'getSize'));
Assert::false(method_exists(Propel\Runtime\Map\ColumnMap::class, 'getType'));

$envelopeReport = [
    'skippedRows' => [
        'header' => ['FirstName', 'Envelope', 'LastName'],
        'rows' => [2 => ['Pat', '42', 'Lee']],
        'financeColumns' => [1],
    ],
];
$hidden = ImportBatchService::skippedCsv($envelopeReport, false);
$hiddenReader = Reader::fromString($hidden);
$hiddenReader->setHeaderOffset(0);
$hiddenReader->setEscape('');
Assert::same(['FirstName', 'LastName'], $hiddenReader->getHeader());
Assert::same(['Pat', 'Lee'], array_values($hiddenReader->nth(0)));

$shown = ImportBatchService::skippedCsv($envelopeReport, true);
$shownReader = Reader::fromString($shown);
$shownReader->setHeaderOffset(0);
$shownReader->setEscape('');
Assert::same(['FirstName', 'Envelope', 'LastName'], $shownReader->getHeader());
Assert::same(['Pat', '42', 'Lee'], array_values($shownReader->nth(0)));

$legacy = [
    'skippedRows' => [
        'header' => ['FirstName', 'Envelope Number', 'LastName'],
        'rows' => [3 => ['Pat', '42', 'Lee']],
    ],
];
$legacyHidden = ImportBatchService::skippedCsv($legacy, false);
$legacyReader = Reader::fromString($legacyHidden);
$legacyReader->setHeaderOffset(0);
$legacyReader->setEscape('');
Assert::same(['FirstName', 'LastName'], $legacyReader->getHeader());
Assert::same(['Pat', 'Lee'], array_values($legacyReader->nth(0)));
Assert::false(str_contains($legacyHidden, '42'));

$legacyShown = ImportBatchService::skippedCsv($legacy, true);
$legacyShownReader = Reader::fromString($legacyShown);
$legacyShownReader->setHeaderOffset(0);
$legacyShownReader->setEscape('');
Assert::same(['FirstName', 'Envelope Number', 'LastName'], $legacyShownReader->getHeader());
Assert::same(['Pat', '42', 'Lee'], array_values($legacyShownReader->nth(0)));
