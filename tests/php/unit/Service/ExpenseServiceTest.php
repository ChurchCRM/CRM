<?php

declare(strict_types=1);

use ChurchCRM\Exceptions\ExpenseValidationException;
use ChurchCRM\Service\ExpenseService;
use ChurchCRM\Service\ExpenseStatus;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

foreach ([
    ['0.01', '0.01'],
    [15, '15.00'],
    ['15.1', '15.10'],
    ['99999999.99', '99999999.99'],
    ['100000000', null],
    ['1.001', null],
    ['0.00', null],
    ['-0.01', null],
    ['1e2', null],
    [[], null],
    [true, null],
] as [$input, $expected]) {
    Assert::same($expected, ExpenseService::normalizeAmount($input));
}

Assert::true(ExpenseStatus::Paid->canCancel());
Assert::false(ExpenseStatus::Cancelled->canCancel());

$error = Assert::exception(
    static fn () => ExpenseService::validateFields([
        'payee' => '<b></b>',
        'date' => '2026-02-29',
        'amount' => '0',
        'categoryId' => [],
        'fundId' => 128,
        'method' => 'UNKNOWN',
    ]),
    ExpenseValidationException::class
);
Assert::same(['payee', 'date', 'amount', 'categoryId', 'fundId', 'method'], array_keys($error->errors));
