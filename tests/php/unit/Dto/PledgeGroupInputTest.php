<?php

declare(strict_types=1);

use ChurchCRM\dto\PledgeGroupInput;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$payload = static fn (array $fields, array $funds): object => (object) ([
    'type' => 'Pledge', 'FamilyID' => 9, 'Date' => '2026-01-05', 'FYID' => 30, 'schedule' => 'Monthly',
    'FundSplit' => array_map(static fn (array $fund): object => (object) $fund, $funds),
] + $fields);
$fund = ['FundID' => 1, 'Amount' => 120, 'NonDeductible' => 0, 'Comment' => '', 'InstallmentAmount' => 50];

$total = PledgeGroupInput::fromPayload($payload(['amountBasis' => 'total'], [$fund]));
Assert::null($total->funds[0]['installmentAmount']);
Assert::null($total->firstInstallment);

$installment = PledgeGroupInput::fromPayload($payload(
    ['amountBasis' => 'installment', 'firstInstallment' => '2026-01-01', 'lastInstallment' => '2026-12-31'],
    [$fund],
));
Assert::same(50.0, $installment->funds[0]['installmentAmount']);
Assert::same('2026-01-01', $installment->firstInstallment);

$rows = PledgeGroupInput::fromPayload($payload([], [
    ['FundID' => 1, 'Amount' => 10, 'Id' => 41],
    ['FundID' => 1, 'Amount' => 20, 'Id' => 0],
    ['FundID' => 2, 'Amount' => 30],
]));
Assert::same([41, 0, null], array_column($rows->funds, 'rowId'));
