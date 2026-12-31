<?php

declare(strict_types=1);

use ChurchCRM\Service\GivingStatementService;
use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';

$cases = [
    'flagged, closed deposit' => [[true, 'CHECK', true, false], GivingStatementService::CONFIRM_PROBLEM],
    'flagged card, no deposit' => [[true, 'CREDITCARD', null, false], GivingStatementService::CONFIRM_PROBLEM],
    'flagged import' => [[true, 'CASH', null, true], GivingStatementService::CONFIRM_PROBLEM],
    'card, open deposit' => [[false, 'CREDITCARD', false, false], GivingStatementService::CONFIRM_OPEN_DEPOSIT],
    'draft, open deposit' => [[false, 'BANKDRAFT', false, false], GivingStatementService::CONFIRM_OPEN_DEPOSIT],
    'card, closed deposit' => [[false, 'CREDITCARD', true, false], null],
    'cash, open deposit' => [[false, 'CASH', false, false], null],
    'check, open deposit' => [[false, 'CHECK', false, false], null],
    'cash, no deposit' => [[false, 'CASH', null, false], GivingStatementService::CONFIRM_NO_DEPOSIT],
    'card, no deposit' => [[false, 'CREDITCARD', null, false], GivingStatementService::CONFIRM_NO_DEPOSIT],
    'imported check, no deposit' => [[false, 'CHECK', null, true], GivingStatementService::CONFIRM_IMPORTED],
    'imported card, no deposit' => [[false, 'CREDITCARD', null, true], GivingStatementService::CONFIRM_IMPORTED],
    'imported, later deposited' => [[false, 'CHECK', true, true], null],
    'no method, closed deposit' => [[false, null, true, false], null],
    'gift in kind, no deposit' => [[false, 'NONCASH', null, false], null],
    'gift in kind, open deposit' => [[false, 'NONCASH', false, false], null],
    'gift in kind, closed deposit' => [[false, 'NONCASH', true, false], null],
    'flagged gift in kind, closed deposit' => [[true, 'NONCASH', true, false], GivingStatementService::CONFIRM_PROBLEM],
    'flagged gift in kind, no deposit' => [[true, 'NONCASH', null, false], GivingStatementService::CONFIRM_PROBLEM],
    'flagged imported gift in kind' => [[true, 'NONCASH', null, true], GivingStatementService::CONFIRM_PROBLEM],
    'imported gift in kind' => [[false, 'NONCASH', null, true], null],
];

foreach ($cases as $name => [$arguments, $expected]) {
    Assert::same($expected, GivingStatementService::confirmCategory(...$arguments), $name);
}
