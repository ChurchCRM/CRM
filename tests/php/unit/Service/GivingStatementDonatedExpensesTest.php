<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Config;
use ChurchCRM\model\ChurchCRM\Expense;
use ChurchCRM\model\ChurchCRM\ExpenseCategory;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\Service\GivingStatementService;
use ChurchCRM\Utils\CurrencyFormatter;
use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';

SystemURLs::init('', '', dirname(__DIR__, 4) . '/src');

$configs = [];
foreach ([
    'sThousandsSeparator' => ',',
    'sDecimalSeparator' => '.',
    'sCurrency' => '$',
    'sCurrencyPosition' => 'before',
    'sDefaultCountry' => 'United States',
] as $name => $value) {
    $row = new Config();
    $row->setName($name);
    $row->setValue($value);
    $configs[] = $row;
}
SystemConfig::init($configs, false);

$family = new Family();
$family->setId(1);
$family->setName('Hart');
$family->setAddress1('12 Elm Street');
$family->setCity('Ottawa');
$family->setState('ON');
$family->setZip('K1A 0B1');
$family->setCountry('Canada');
$family->setDateDeactivated(null);

$gift = new Pledge();
$gift->setId(1);
$gift->setGroupKey('CASH-1');
$gift->setAmount('50.00');
$gift->setNonDeductible('0.00');
$gift->setMethod('CASH');
$gift->setDate('2025-03-01');
$gift->setFamId(1);
$gift->setFamily($family);

$category = new ExpenseCategory();
$category->setName('Food and Hospitality');
$expense = new Expense();
$expense->setDate('2025-04-02');
$expense->setAmount('33.21');
$expense->setDescription('Youth snacks');
$expense->setFamId(1);
$expense->setExpenseCategory($category);

$plain = GivingStatementService::families(['family-1' => [$gift]])[0];
$with = GivingStatementService::families(['family-1' => [$gift]], false, 0, ['family-1' => [$expense]])[0];

Assert::same($plain['total'], $with['total'], 'A donated expense is in no total');
Assert::same($plain['deductible'], $with['deductible'], 'nor in the deductible amount');
Assert::same($plain['goods_services'], $with['goods_services']);
Assert::same($plain['gifts'], $with['gifts'], 'nor in the gift list');
Assert::same([], $plain['donated_expenses']);
Assert::same('', $plain['donated_note']);

Assert::count(1, $with['donated_expenses']);
Assert::same('Food and Hospitality: Youth snacks', $with['donated_expenses'][0]['description']);
Assert::same(CurrencyFormatter::format('33.21'), $with['donated_expenses'][0]['amount']);
Assert::contains('not included in the totals above', $with['donated_note']);
Assert::contains('no goods or services in return for these expenses', $with['donated_note'], 'US terms add the affirmation');
