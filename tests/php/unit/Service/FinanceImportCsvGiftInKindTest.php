<?php

declare(strict_types=1);

use ChurchCRM\Exceptions\ImportRowsInvalidException;
use ChurchCRM\Service\FinanceImportCsv;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$csv = ['headers' => ['Family', 'Date', 'Amount', 'Fund', 'Method', 'Check', 'Note', 'Deductible'], 'rows' => [
    2 => ['Hart', '2024-01-07', '250', 'General', 'Gift in kind', '', 'Piano bench', ''],
    3 => ['Hart', '2024-01-08', '40', 'General', 'in kind', '1001', 'Box of hymnals', 'yes'],
    4 => ['Ray', '2024-01-09', '75', 'Mission', 'NonCash', '', 'Folding tables', ''],
    5 => ['Ray', '2024-01-10', '20', 'Mission', 'non-cash', '', '', ''],
    6 => ['Ray', '2024-01-11', '20', 'Mission', 'gift in kind', '', 'Coffee maker', 'no'],
    7 => ['Lee', '2024-01-12', '20', 'General', 'Cash', '', '', ''],
]];
$mapping = ['family' => '0', 'date' => '1', 'amount' => '2', 'fund' => '3', 'method' => '4', 'check' => '5', 'note' => '6', 'deductible' => '7'];

$error = Assert::exception(fn (): array => FinanceImportCsv::map($csv, 'Payment', $mapping), ImportRowsInvalidException::class);
Assert::same([5, 6], array_keys($error->errors), 'A gift in kind needs a note and has no non-deductible amount');
Assert::match('CSV record 5: Describe what was given.', $error->errors[5]);
Assert::match('CSV record 6: A gift in kind has no non-deductible amount.', $error->errors[6]);

$records = FinanceImportCsv::map($csv, 'Payment', $mapping, skipInvalid: true);
Assert::same(['NONCASH', 'NONCASH', 'NONCASH', null, null, 'CASH'], array_column($records, 'method'), 'Gift in kind, in kind and noncash all map to NONCASH');
Assert::null($records[3]['check'], 'A gift in kind keeps no check number');
Assert::same('Piano bench', $records[2]['note'], 'The note says what was given');
Assert::same(25000, $records[2]['cents'], "The amount is the giver's estimate");
