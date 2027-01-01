<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Config;
use ChurchCRM\model\ChurchCRM\Map\DonationFundTableMap;
use ChurchCRM\model\ChurchCRM\Map\ExpenseBudgetTableMap;
use ChurchCRM\model\ChurchCRM\Map\ExpenseCategoryTableMap;
use ChurchCRM\model\ChurchCRM\Map\ExpenseTableMap;
use ChurchCRM\model\ChurchCRM\Map\PledgeTableMap;
use ChurchCRM\Service\ExpenseReportService;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

SystemURLs::init('', '', dirname(__DIR__, 4) . '/src');
$july = new Config();
$july->setName('iFYMonth');
$july->setValue('7');
SystemConfig::init([$july], false);

// A July fiscal year runs from July of one year to June of the next.
Assert::same(['fyid' => 30, 'from' => '2025-07-01', 'to' => '2026-06-30'], ExpenseReportService::period(['fyid' => '30']));
Assert::same(['fyid' => 0, 'from' => '2026-01-01', 'to' => '2026-03-31'], ExpenseReportService::period(['fyid' => '30', 'from' => '2026-03-31', 'to' => '2026-01-01']));
Assert::same(ExpenseReportService::period([]), ExpenseReportService::period(['fyid' => 'x', 'from' => '2026-02-30', 'to' => '2026-03-01']));

$container = Propel::getServiceContainer();
$container->setAdapterClass('default', 'sqlite');
$manager = new ConnectionManagerSingle('default');
$manager->setConfiguration(['dsn' => 'sqlite::memory:', 'user' => '', 'password' => '']);
$container->setConnectionManager($manager);
$container->setDefaultDatasource('default');
$container->initDatabaseMaps(['default' => [DonationFundTableMap::class, ExpenseBudgetTableMap::class, ExpenseCategoryTableMap::class, ExpenseTableMap::class, PledgeTableMap::class]]);
$db = Propel::getConnection('default');
$db->exec('CREATE TABLE donationfund_fun (fun_ID INTEGER PRIMARY KEY, fun_Active TEXT, fun_Name TEXT, fun_Description TEXT, fun_Order INTEGER, fun_Category TEXT, import_batch_id INTEGER)');
$db->exec('CREATE TABLE expense_category_ecat (ecat_ID INTEGER PRIMARY KEY, ecat_Name TEXT, ecat_Active INTEGER, ecat_Order INTEGER, ecat_fun_ID INTEGER)');
$db->exec('CREATE TABLE expense_budget_ebud (ebud_ecat_ID INTEGER, ebud_FYID INTEGER, ebud_Amount NUMERIC, PRIMARY KEY (ebud_ecat_ID, ebud_FYID))');
$db->exec('CREATE TABLE expense_exp (exp_ID INTEGER PRIMARY KEY, exp_Status TEXT, exp_Date TEXT, exp_Payee TEXT, exp_ecat_ID INTEGER, exp_fun_ID INTEGER, exp_Amount NUMERIC, exp_Description TEXT, exp_Method TEXT, exp_Reference TEXT, exp_PaidDate TEXT, exp_Version INTEGER, exp_CreatedDate TEXT, exp_EnteredBy INTEGER)');
$db->exec('CREATE TABLE pledge_plg (plg_plgID INTEGER PRIMARY KEY, plg_FamID INTEGER, plg_PerID INTEGER, plg_FYID INTEGER, plg_date TEXT, plg_amount NUMERIC, plg_installment_amount NUMERIC, plg_first_installment TEXT, plg_last_installment TEXT, plg_schedule TEXT, plg_method TEXT, plg_comment TEXT, plg_DateLastEdited TEXT, plg_EditedBy INTEGER, plg_PledgeOrPayment TEXT, plg_fundID INTEGER, plg_depID INTEGER, plg_CheckNo TEXT, plg_TransferReference TEXT, plg_Problem INTEGER, plg_scanString TEXT, plg_aut_ID TEXT, plg_aut_Cleared TEXT, plg_aut_ResultID TEXT, plg_NonDeductible NUMERIC, plg_GroupKey TEXT, import_batch_id INTEGER)');
$db->exec("INSERT INTO donationfund_fun (fun_ID, fun_Name, fun_Order) VALUES (1, 'General', 1), (2, 'Building', 2), (3, 'Idle', 3)");
$db->exec("INSERT INTO expense_category_ecat (ecat_ID, ecat_Name, ecat_Order) VALUES (1, 'Supplies', 1), (2, 'Office', 2), (3, 'Unused', 3)");
$db->exec("INSERT INTO pledge_plg (plg_plgID, plg_date, plg_fundID, plg_amount, plg_PledgeOrPayment, plg_method, plg_Problem, plg_GroupKey) VALUES
    (1, '2025-07-01', 1, 100.10, 'Payment', 'CHECK', NULL, 'a'),
    (2, '2026-06-30', 1, 0.20, 'Payment', NULL, 0, ''),
    (3, '2025-06-30', 1, 500, 'Payment', 'CASH', NULL, 'b'),
    (4, '2025-08-01', 1, 900, 'Pledge', NULL, NULL, 'c'),
    (5, '2025-08-01', 1, 300, 'Payment', 'NONCASH', NULL, 'd'),
    (6, '2025-08-01', 1, 40, 'Payment', 'CASH', 1, 'e'),
    (7, '2025-08-01', 2, 60, 'Payment', 'CASH', 0, 'e'),
    (8, '2025-08-01', 2, 25, 'Payment', 'CASH', NULL, 'f')");
$db->exec("INSERT INTO expense_exp (exp_ID, exp_Status, exp_Date, exp_ecat_ID, exp_fun_ID, exp_Amount) VALUES
    (1, 'paid', '2025-07-01', 1, 1, 30.10),
    (2, 'paid', '2026-06-30', 1, 2, 40),
    (3, 'paid', '2025-09-01', 2, 1, 0.20),
    (4, 'cancelled', '2025-09-01', 2, 1, 999),
    (5, 'paid', '2026-07-01', 1, 1, 999)");

// Payment "e" has one flagged row, so both of its fund rows stay out, as on a statement.
Assert::same([
    'funds' => [
        ['id' => 1, 'name' => 'General', 'received' => '100.30', 'spent' => '30.30', 'difference' => '70.00'],
        ['id' => 2, 'name' => 'Building', 'received' => '25.00', 'spent' => '40.00', 'difference' => '-15.00'],
    ],
    'categories' => [
        ['id' => 1, 'name' => 'Supplies', 'spent' => '70.10', 'budget' => null, 'left' => null, 'over' => false],
        ['id' => 2, 'name' => 'Office', 'spent' => '0.20', 'budget' => null, 'left' => null, 'over' => false],
    ],
    'totals' => ['received' => '125.30', 'spent' => '70.30', 'difference' => '55.00'],
    'budgeted' => false,
    'budgetTotals' => ['budget' => '0.00', 'spent' => '0.00', 'left' => '0.00'],
], (new ExpenseReportService())->moneyInOut('2025-07-01', '2026-06-30'));

// Budgets: no row means no budget; a row of 0 is a budget of 0. A budgeted category with no spending still shows.
$db->exec("INSERT INTO expense_budget_ebud VALUES (1, 30, 60.00), (2, 30, 0.00), (3, 30, 100.00), (1, 29, 999.00)");
$budgeted = (new ExpenseReportService())->moneyInOut('2025-07-01', '2026-06-30', 30);
Assert::true($budgeted['budgeted']);
Assert::same([
    ['id' => 1, 'name' => 'Supplies', 'spent' => '70.10', 'budget' => '60.00', 'left' => '-10.10', 'over' => true],
    ['id' => 2, 'name' => 'Office', 'spent' => '0.20', 'budget' => '0.00', 'left' => '-0.20', 'over' => true],
    ['id' => 3, 'name' => 'Unused', 'spent' => '0.00', 'budget' => '100.00', 'left' => '100.00', 'over' => false],
], $budgeted['categories']);
Assert::same(['budget' => '160.00', 'spent' => '70.30', 'left' => '89.70'], $budgeted['budgetTotals']);
Assert::null((new ExpenseReportService())->moneyInOut('2025-07-01', '2026-06-30', 31)['categories'][0]['budget']);

// The selector always includes the requested year, even one older than the first gift or expense.
$oldestRequested = ExpenseReportService::fiscalYears(10);
Assert::same(10, end($oldestRequested)['id']);
Assert::same(ExpenseReportService::fiscalYears(), ExpenseReportService::fiscalYears(30));
