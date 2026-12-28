<?php

declare(strict_types=1);

use ChurchCRM\Exceptions\ImportRowsInvalidException;
use ChurchCRM\Service\FinanceImportCsv;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$csv = ['headers' => ['Family', 'Date', 'Amount', 'Fund'], 'rows' => [
    2 => ['Hart', '2024-01-07', '10', 'General'],
    3 => ['Hart', 'not a date', '10', 'General'],
    4 => ['Hart', '2024-01-08', '-5', 'General'],
    5 => ['Ray', '2024-01-09', '12abc', 'Mission'],
]];
$mapping = ['family' => '0', 'date' => '1', 'amount' => '2', 'fund' => '3'];

$error = Assert::exception(fn (): array => FinanceImportCsv::map($csv, 'Payment', $mapping), ImportRowsInvalidException::class);
Assert::same([3, 5], array_keys($error->errors), 'Every unreadable record is reported in one pass');
Assert::match('CSV record 3: %a%', $error->errors[3]);
Assert::match('CSV record 5: %a%decimal separator.', $error->errors[5]);

$records = FinanceImportCsv::map($csv, 'Payment', $mapping, skipInvalid: true);
Assert::same([null, 'invalid', 'refund', 'invalid'], array_column($records, 'skip'), 'Unreadable records are skipped beside the readable ones');
Assert::same(['Ray', 'Mission'], [$records[5]['family'], $records[5]['fund']], 'A skipped record keeps its family and fund values');
Assert::match('%a%decimal separator.', $records[5]['error']);
Assert::same(1000, $records[2]['cents'], 'A readable record is mapped as before');
