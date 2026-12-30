<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Config;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Service\GivingStatementService;
use ChurchCRM\Utils\CurrencyFormatter;
use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';

// A flagged payment is left off the PDF, the email and the CSV (#13437), and the preview's
// reconciled totals (#13440) leave out exactly those payments: each statement's total plus its
// flagged payments is its whole ledger, and the CSV total plus every flagged payment is the run's.

SystemURLs::init('', '', dirname(__DIR__, 4) . '/src');

$configs = [];
foreach ([
    'sThousandsSeparator' => ',',
    'sDecimalSeparator' => '.',
    'sCurrency' => '$',
    'sCurrencyPosition' => 'before',
    'sDateFormatLong' => 'm/d/Y',
] as $name => $value) {
    $row = new Config();
    $row->setName($name);
    $row->setValue($value);
    $configs[] = $row;
}
SystemConfig::init($configs, false);

$family = static function (int $id, string $name): Family {
    $family = new Family();
    $family->setId($id);
    $family->setName($name);
    $family->setDateDeactivated(null);

    return $family;
};
$money = static fn (string $amount): string => CurrencyFormatter::format((float) $amount);
$smith = $family(1, 'Smith');
$jones = $family(2, 'Jones');

$payment = static function (int $id, string $groupKey, string $amount, ?Family $family, array $fields = []): Pledge {
    $pledge = new Pledge();
    $pledge->setId($id);
    $pledge->setGroupKey($groupKey);
    $pledge->setAmount($amount);
    $pledge->setNonDeductible('0.00');
    $pledge->setDate('2025-06-01');
    $pledge->setMethod($fields['method'] ?? 'CHECK');
    $pledge->setDepId(array_key_exists('deposit', $fields) ? $fields['deposit'] : 1);
    $pledge->setProblem($fields['problem'] ?? false);
    if ($family !== null) {
        $pledge->setFamId($family->getId());
        $pledge->setFamily($family);
    }

    return $pledge;
};

// Smith: a split check, a flagged split check, a card gift in an open deposit.
// Jones: only a flagged gift, so no statement. Anonymous: a cash gift on no deposit and a flagged one.
$smithSplit = [$payment(1, 'chk-1', '60.00', $smith), $payment(2, 'chk-1', '40.00', $smith)];
$smithFlagged = [$payment(3, 'chk-2', '200.00', $smith, ['problem' => true]), $payment(4, 'chk-2', '50.00', $smith, ['problem' => true])];
$smithCard = $payment(5, 'card-1', '75.00', $smith, ['method' => 'CREDITCARD', 'deposit' => 2]);
$jonesFlagged = $payment(6, 'chk-3', '30.00', $jones, ['problem' => true]);
$anonCash = $payment(7, 'anon-1', '25.00', null, ['method' => 'CASH', 'deposit' => null]);
$anonFlagged = $payment(8, 'anon-2', '15.00', null, ['method' => 'CASH', 'problem' => true]);

// The run as paymentsByStatement() and anonymousPayments() return it: no flagged payment.
$groups = ['family-1' => [...$smithSplit, $smithCard]];
$anonymous = [$anonCash];
$summary = GivingStatementService::summary($groups, $anonymous);

$lists = GivingStatementService::confirmLists(
    [...$smithSplit, ...$smithFlagged, $smithCard, $jonesFlagged, $anonCash, $anonFlagged],
    [1 => 'family-1', 2 => 'family-1', 5 => 'family-1', 3 => 'family-1', 4 => 'family-1', 6 => 'family-2'],
    [1 => true, 2 => false],
    []
);
$problem = $lists[GivingStatementService::CONFIRM_PROBLEM];

Assert::same(1, $summary['statements']);
Assert::same(2, $summary['gifts']);
Assert::same(3, $summary['allocations']);
Assert::same($money('175.00'), $summary['total']);
Assert::same($money('200.00'), $summary['csvTotal']);

// Counted as the preview counts: by gift, with the split rows as allocations.
Assert::same(3, $problem['count']);
Assert::same(4, $problem['allocations']);
Assert::same($money('295.00'), $problem['total']);
Assert::contains('3 payments (' . $money('295.00') . ')', $problem['text']);
Assert::same(
    [['Smith', $money('250.00'), 2], ['Jones', $money('30.00'), 1], ['Anonymous', $money('15.00'), 1]],
    array_map(static fn (array $statement): array => [$statement['name'], $statement['total'], count($statement['payments'])], $problem['statements'])
);

// Every statement and the CSV reconcile with the whole ledger, flagged payments included.
$ledger = GivingStatementService::summary(
    ['family-1' => [...$smithSplit, ...$smithFlagged, $smithCard], 'family-2' => [$jonesFlagged]],
    [$anonCash, $anonFlagged]
);
Assert::same(['Jones' => $money('30.00'), 'Smith' => $money('425.00')], array_column($ledger['recipients'], 'total', 'name'));
Assert::same($money('175.00'), array_column($summary['recipients'], 'total', 'name')['Smith']); // $425.00 - $250.00 flagged
Assert::same($money('495.00'), $ledger['csvTotal']); // $200.00 CSV + $295.00 flagged

// The card gift stays on Smith's statement, so it is listed to confirm. The anonymous cash gift on no
// deposit is in the CSV, so it is listed under "Anonymous" with a sentence of its own.
Assert::same($money('75.00'), $lists[GivingStatementService::CONFIRM_OPEN_DEPOSIT]['total']);
Assert::same(['Smith'], array_column($lists[GivingStatementService::CONFIRM_OPEN_DEPOSIT]['statements'], 'name'));
$noDeposit = $lists[GivingStatementService::CONFIRM_NO_DEPOSIT];
Assert::same(1, $noDeposit['count']);
Assert::same(1, $noDeposit['anonymous']);
Assert::same($money('25.00'), $noDeposit['total']);
Assert::same(['Anonymous'], array_column($noDeposit['statements'], 'name'));
Assert::same('1 anonymous payment (' . $money('25.00') . ') is not on any deposit. It is in the CSV and on no statement: confirm it, or put it on a deposit.', $noDeposit['text']);
Assert::same(0, $lists[GivingStatementService::CONFIRM_OPEN_DEPOSIT]['anonymous']);

// A payment the run leaves off for another reason (the minimum) is on no list.
$dropped = $payment(11, 'chk-6', '5.00', $jones, ['deposit' => null]);
Assert::same(0, GivingStatementService::confirmLists([$dropped], [], [], [])[GivingStatementService::CONFIRM_NO_DEPOSIT]['count']);

// A Deposit Date run reaches a payment only through its deposit's date. Its problem list also names
// the period's flagged payments on no deposit or on a deposit dated outside the period, each once,
// so the run's own selection still reconciles: ledger minus problem list is statements plus CSV.
$smithNoDeposit = $payment(9, 'chk-4', '35.00', $smith, ['problem' => true, 'deposit' => null]);
$smithOutside = $payment(10, 'chk-5', '45.00', $smith, ['problem' => true, 'deposit' => 3]);
$byDepositDate = [...$smithSplit, ...$smithFlagged];
$flaggedByPaymentDate = [...$smithFlagged, $smithNoDeposit, $smithOutside];
$selection = GivingStatementService::mergePayments($byDepositDate, $flaggedByPaymentDate);
Assert::same([1, 2, 3, 4, 9, 10], array_map(static fn (Pledge $row): int => (int) $row->getId(), $selection));

$depositRun = GivingStatementService::summary(['family-1' => $smithSplit], []);
$depositLists = GivingStatementService::confirmLists(
    $selection,
    array_fill_keys([1, 2, 3, 4, 9, 10], 'family-1'),
    [1 => true, 3 => true],
    []
);
$depositProblem = $depositLists[GivingStatementService::CONFIRM_PROBLEM];
Assert::same(3, $depositProblem['count']);
Assert::same(4, $depositProblem['allocations']);
Assert::same($money('330.00'), $depositProblem['total']);
Assert::same(0, $depositLists[GivingStatementService::CONFIRM_NO_DEPOSIT]['count']);
$depositLedger = GivingStatementService::summary(['family-1' => $selection], []);
Assert::same($money('430.00'), $depositLedger['csvTotal']);
Assert::same($money('100.00'), $depositRun['csvTotal']); // $430.00 - $330.00 flagged
Assert::same($money('100.00'), $depositRun['total']);

// A payment is one group key: one flagged fund row flags all of it. A legacy split payment with one
// flagged and one unflagged row is listed whole as a problem, and none of it is on the statement.
$legacyFlagged = $payment(12, 'chk-7', '40.00', $smith, ['problem' => true]);
$legacyUnflagged = $payment(13, 'chk-7', '60.00', $smith);
$legacyUnflagged->setVirtualColumn(PledgeQuery::PAYMENT_FLAGGED, 1);
Assert::true($legacyUnflagged->isPaymentFlagged());
Assert::false($payment(14, 'chk-8', '10.00', $smith)->isPaymentFlagged());
$legacyLists = GivingStatementService::confirmLists([$legacyFlagged, $legacyUnflagged], [12 => 'family-1', 13 => 'family-1'], [1 => true], []);
Assert::same(1, $legacyLists[GivingStatementService::CONFIRM_PROBLEM]['count']);
Assert::same(2, $legacyLists[GivingStatementService::CONFIRM_PROBLEM]['allocations']);
Assert::same($money('100.00'), $legacyLists[GivingStatementService::CONFIRM_PROBLEM]['total']);

// Every payment of a list is named, however many there are, so staff can open each one.
$undeposited = array_map(static fn (int $id): Pledge => $payment(100 + $id, "nd-$id", '1.00', $smith, ['deposit' => null]), range(1, 101));
$long = GivingStatementService::confirmLists($undeposited, array_fill_keys(range(101, 201), 'family-1'), [], [])[GivingStatementService::CONFIRM_NO_DEPOSIT];
Assert::same(101, $long['count']);
Assert::same($money('101.00'), $long['total']);
Assert::count(101, $long['statements'][0]['payments']);
Assert::same($money('101.00'), $long['statements'][0]['total']);
Assert::false(array_key_exists('more', $long));
