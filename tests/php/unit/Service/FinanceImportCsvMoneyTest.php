<?php

declare(strict_types=1);

use ChurchCRM\Service\FinanceImportCsv;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$map = static function (array $rows, string $decimal): array {
    $csv = ['headers' => ['Family', 'Date', 'Amount', 'Method', 'Check'], 'rows' => []];
    foreach ($rows as $index => $row) {
        $csv['rows'][$index + 2] = array_pad($row, 5, '');
    }

    return FinanceImportCsv::map($csv, 'Payment', ['family' => '0', 'date' => '1', 'amount' => '2', 'method' => '3', 'check' => '4'], 'iso', $decimal);
};
$cents = static fn (string $amount, string $decimal): int => $map([['Hart', '2024-01-07', $amount]], $decimal)[2]['cents'];
$nbsp = "\u{00A0}";

foreach ([
    '1234.56' => 123456, '1,234.56' => 123456, '$25' => 2500, '25.5' => 2550, '£ 10.00' => 1000,
    "US\${$nbsp}999,999.99" => 99999999, '12.30 €' => 1230, '-25.00' => -2500, '$-25.00' => -2500, '-$25.00' => -2500, '0.00' => 0,
] as $amount => $expected) {
    Assert::same($expected, $cents((string) $amount, '.'), "Decimal point reads $amount");
}
foreach ([
    '1.234,56' => 123456, '25,00' => 2500, "R\${$nbsp}1.234,56" => 123456, '€12,3' => 1230, "12,30{$nbsp}€" => 1230, '-25,00' => -2500, '0' => 0,
] as $amount => $expected) {
    Assert::same($expected, $cents((string) $amount, ','), "Decimal comma reads $amount");
}

foreach ([['1.234', '.'], ['1,50', '.'], ['25.00', ','], ['abc12', '.'], ['12 abc', '.'], ['ABC12', '.'], ['ABC$12', '.'], ['١٢', '.'], ['１２', '.'], ['1٢', '.'],['REF 12', '.'], ['12.30 EUR', '.'], ['--25', '.'], ['-$-25', '.'], ['1,000,000', '.'], ['(25.00)', '.'], ['25.001', '.']] as [$amount, $decimal]) {
    Assert::exception(fn (): int => $cents($amount, $decimal), InvalidArgumentException::class, '%a%decimal separator.');
}
Assert::exception(fn (): int => $cents('25', ';'), InvalidArgumentException::class, 'Choose the decimal separator used in your export.');

$records = $map([['Hart', '2024-01-07', '10', 'Online'], ['Hart', '2024-01-07', '10', 'PayPal', '42'], ['Hart', '2024-01-07', '10', 'Cheque'], ['Hart', '2024-01-07', '-5'], ['Hart', '2024-01-07', '0']], '.');
Assert::same([null, 'CHECK', 'CHECK', null, null], array_column($records, 'method'), 'Unknown methods are blank unless a check number says check');
Assert::same([null, null, null, 'refund', 'zero'], array_column($records, 'skip'), 'Refunds and zero amounts are flagged to skip');

$records = $map([['Hart', 'not a date', '-5', '', 'x'], ['Hart', '', '0', '', '-1']], '.');
Assert::same(['refund', 'zero'], array_column($records, 'skip'), 'A refund or zero row with a bad date or check number is still only skipped');
