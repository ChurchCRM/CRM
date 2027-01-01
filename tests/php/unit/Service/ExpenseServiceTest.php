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

// A request needs a person and what it was for; its fund can wait, and a payment is recorded later.
$error = Assert::exception(
    static fn () => ExpenseService::validateFields(['personId' => '', 'date' => '2026-06-15', 'amount' => '5', 'categoryId' => 1, 'fundId' => 'x', 'payTo' => str_repeat('a', 256)], true),
    ExpenseValidationException::class
);
Assert::same(['personId', 'fundId', 'description', 'payTo'], array_keys($error->errors));
$request = ExpenseService::validateFields([
    'personId' => 5, 'date' => '2026-06-15', 'amount' => '5', 'categoryId' => 1, 'fundId' => '', 'description' => 'Snacks', 'method' => 'CASH', 'reference' => '12',
], true);
Assert::null($request['fundId']);
Assert::same(['', ''], [$request['method'], $request['reference']]);

foreach ([null, 'CASH', ['date' => '2026-02-30', 'method' => 'BARTER', 'reference' => '']] as $payment) {
    $error = Assert::exception(static fn () => ExpenseService::validatePayment($payment), ExpenseValidationException::class);
    Assert::same(['date', 'method'], array_keys($error->errors));
}
Assert::same(
    ['date' => '2026-06-20', 'method' => 'CHECK', 'reference' => '204'],
    ExpenseService::validatePayment(['date' => '2026-06-20', 'method' => 'CHECK', 'reference' => ' 204 '])
);

// The choice to keep a request as a donation is read only on a request, and only when it is on.
$donateInput = ['personId' => 5, 'date' => '2026-06-15', 'amount' => '5', 'categoryId' => 1, 'fundId' => '', 'description' => 'Snacks'];
Assert::true(ExpenseService::validateFields($donateInput + ['donate' => '1'], true)['donate']);
Assert::false(ExpenseService::validateFields($donateInput + ['donate' => '0'], true)['donate']);
Assert::false(ExpenseService::validateFields($donateInput, true)['donate']);
Assert::false(ExpenseService::validateFields(['payee' => 'Acme', 'date' => '2026-06-15', 'amount' => '5', 'categoryId' => 1, 'fundId' => 1, 'donate' => '1'])['donate'], 'a bill is never donated');
