<?php

declare(strict_types=1);

use ChurchCRM\Exceptions\ImportRowsInvalidException;
use ChurchCRM\Service\FinanceImportCsv;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$csv = ['headers' => ['Family', 'Date', 'Amount', 'Fund', 'Note'], 'rows' => [
    2 => ['Hart', '2024-01-07', '15', 'General', 'Kept'],
    3 => ['Hart', 'not a date', '20', 'General', 'Bad date'],
    4 => ['Hart', '2024-01-08', '12.50', 'General', 'Dot amount'],
]];
$mapping = ['family' => '0', 'date' => '1', 'amount' => '2', 'fund' => '3'];

$errorsFor = static function (array $mapping, string $dateOrder = 'iso', string $decimal = '.') use ($csv): array {
    try {
        FinanceImportCsv::map($csv, 'Payment', $mapping, $dateOrder, $decimal);

        return [];
    } catch (ImportRowsInvalidException $error) {
        return $error->errors;
    }
};

$displayed = $errorsFor($mapping);
Assert::same([3], array_keys($displayed), 'With a decimal point only the bad date cannot be read');
$signature = FinanceImportCsv::rowErrorSignature('Payment', $mapping, 'iso', '.', $displayed);

Assert::same($signature, FinanceImportCsv::rowErrorSignature('Payment', ['amount' => 2, 'date' => '1', 'family' => '0', 'fund' => '3', 'note' => ''], 'iso', '.', $displayed), 'The same displayed settings and list give the same signature');

$comma = $errorsFor($mapping, 'iso', ',');
Assert::same([3, 4], array_keys($comma), 'Changing the decimal separator changes the unreadable records');
Assert::notSame($signature, FinanceImportCsv::rowErrorSignature('Payment', $mapping, 'iso', ',', $comma), 'A changed decimal separator does not match the displayed skip confirmation');

Assert::notSame($signature, FinanceImportCsv::rowErrorSignature('Payment', $mapping, 'dmy', '.', $displayed), 'A changed date order does not match the displayed skip confirmation');
Assert::notSame($signature, FinanceImportCsv::rowErrorSignature('Payment', [...$mapping, 'note' => '4'], 'iso', '.', $displayed), 'A changed source column does not match the displayed skip confirmation');
Assert::notSame($signature, FinanceImportCsv::rowErrorSignature('Payment', $mapping, 'iso', '.', $comma), 'A changed error set does not match the displayed skip confirmation');
Assert::notSame($signature, FinanceImportCsv::rowErrorSignature('both', $mapping, 'iso', '.', $displayed), 'A changed import type does not match the displayed skip confirmation');
