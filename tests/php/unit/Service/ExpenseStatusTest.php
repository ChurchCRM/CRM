<?php

declare(strict_types=1);

use ChurchCRM\Service\ExpenseStatus;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

// Status => action => the status it leads to. Every pair left out is refused.
$bill = [
    'paid' => ['update' => 'paid', 'cancel' => 'cancelled'],
];
$request = [
    'area_review' => ['approve' => 'approved', 'return' => 'returned', 'decline' => 'declined', 'cancel' => 'cancelled'],
    'finance_review' => ['update' => 'finance_review', 'approve' => 'approved', 'return' => 'returned', 'decline' => 'declined', 'cancel' => 'cancelled'],
    'returned' => ['submit' => 'finance_review', 'cancel' => 'cancelled'],
    'approved' => ['pay' => 'paid', 'return' => 'returned', 'cancel' => 'cancelled'],
    'paid' => ['unpay' => 'approved', 'cancel' => 'cancelled'],
    'donated' => ['cancel' => 'cancelled'],
];
$ownRequest = [
    'area_review' => ['cancel' => 'cancelled'],
    'finance_review' => ['update' => 'finance_review', 'cancel' => 'cancelled'],
    'returned' => ['submit' => 'finance_review', 'cancel' => 'cancelled'],
    'approved' => ['pay' => 'paid', 'cancel' => 'cancelled'],
    'paid' => ['unpay' => 'approved', 'cancel' => 'cancelled'],
    'donated' => ['cancel' => 'cancelled'],
];

foreach ([
    'Finance, a bill' => [$bill, false, true],
    "Finance, someone else's request or their own with the setting on" => [$request, true, true],
    'Finance, their own request' => [$ownRequest, true, false],
] as $role => [$table, $isRequest, $mayDecide]) {
    foreach (ExpenseStatus::cases() as $status) {
        // A bill is only ever paid or canceled.
        if (!$isRequest && !in_array($status, [ExpenseStatus::Paid, ExpenseStatus::Cancelled], true)) {
            continue;
        }
        foreach ([...ExpenseStatus::ACTIONS, 'update', 'submit', 'delete'] as $action) {
            Assert::same(
                $table[$status->value][$action] ?? null,
                $status->next($action, $isRequest, $mayDecide)?->value,
                "$role: $action while {$status->value}"
            );
        }
    }
}

// The category's approver decides only while a request waits in area review, and never their own.
$areaOutcomes = ['area_approve' => 'finance_review', 'area_return' => 'returned', 'area_decline' => 'declined'];
foreach (ExpenseStatus::cases() as $status) {
    foreach ($areaOutcomes as $action => $outcome) {
        Assert::same($status === ExpenseStatus::AreaReview ? $outcome : null, $status->next($action, true)?->value, "$action while {$status->value}");
        Assert::null($status->next($action, true, false), "own request: $action while {$status->value}");
        Assert::null($status->next($action, false), "bill: $action while {$status->value}");
    }
}
Assert::same(['area_approve', 'area_return', 'area_decline'], ExpenseStatus::AREA_ACTIONS);
Assert::same(array_keys($areaOutcomes), ExpenseStatus::AREA_ACTIONS);
foreach (ExpenseStatus::AREA_ACTIONS as $action) {
    Assert::notContains($action, ExpenseStatus::ACTIONS);
}

// A returned request goes to the approver again when its category has one, and to Finance otherwise.
Assert::same(ExpenseStatus::AreaReview, ExpenseStatus::Returned->next('submit', true, true, false, true));
Assert::same(ExpenseStatus::FinanceReview, ExpenseStatus::Returned->next('submit', true));

// The requester's own cancel ends once the money is paid. Finance cannot use it, and a bill has none.
foreach (ExpenseStatus::cases() as $status) {
    $open = in_array($status, [ExpenseStatus::AreaReview, ExpenseStatus::FinanceReview, ExpenseStatus::Returned, ExpenseStatus::Approved], true);
    Assert::same($open ? ExpenseStatus::Cancelled : null, $status->next('withdraw', true, false), "withdraw while {$status->value}");
    Assert::null($status->next('withdraw', false));
}
Assert::notContains('withdraw', ExpenseStatus::ACTIONS);

// An approval covers the receipts it was given for, so a request's change only while it is sent back.
foreach (ExpenseStatus::cases() as $status) {
    Assert::same($status === ExpenseStatus::Returned, $status->acceptsReceipts(true), "request receipts while {$status->value}");
}
Assert::true(ExpenseStatus::Paid->acceptsReceipts(false));
Assert::false(ExpenseStatus::Cancelled->acceptsReceipts(false));

Assert::count(count(ExpenseStatus::cases()), array_unique(array_map(static fn (ExpenseStatus $status): string => $status->label(), ExpenseStatus::cases())));

// A request the member keeps as a donation ends as donated, is never paid, and a decision cannot reopen it.
Assert::same(ExpenseStatus::Donated, ExpenseStatus::FinanceReview->next('approve', true, true, true));
Assert::same(ExpenseStatus::Approved, ExpenseStatus::FinanceReview->next('approve', true, true, false));
Assert::null(ExpenseStatus::FinanceReview->next('approve', true, false, true), 'their own donated request waits for someone else');
foreach (['pay', 'unpay', 'return', 'decline', 'approve', 'withdraw', 'update', 'submit'] as $action) {
    Assert::null(ExpenseStatus::Donated->next($action, true, true, true), "donated: $action");
}
Assert::same('Donated', ExpenseStatus::Donated->label());
Assert::false(ExpenseStatus::Donated->acceptsReceipts(true));
