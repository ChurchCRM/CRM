<?php

declare(strict_types=1);

use ChurchCRM\Exceptions\ExpenseValidationException;
use ChurchCRM\model\ChurchCRM\Map\ExpenseBudgetTableMap;
use ChurchCRM\model\ChurchCRM\Map\ExpenseCategoryTableMap;
use ChurchCRM\model\ChurchCRM\Map\ExpenseTableMap;
use ChurchCRM\model\ChurchCRM\Map\FinanceAuditTableMap;
use ChurchCRM\Service\ExpenseBudgetService;
use ChurchCRM\Service\ExpenseCategoryService;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$container = Propel::getServiceContainer();
$container->setAdapterClass('default', 'sqlite');
$manager = new ConnectionManagerSingle('default');
$manager->setConfiguration(['dsn' => 'sqlite::memory:', 'user' => '', 'password' => '']);
$container->setConnectionManager($manager);
$container->setDefaultDatasource('default');
$container->initDatabaseMaps(['default' => [ExpenseBudgetTableMap::class, ExpenseCategoryTableMap::class, ExpenseTableMap::class, FinanceAuditTableMap::class]]);
$db = Propel::getConnection('default');
$db->exec('CREATE TABLE expense_category_ecat (ecat_ID INTEGER PRIMARY KEY, ecat_Name TEXT, ecat_Active INTEGER, ecat_Order INTEGER, ecat_fun_ID INTEGER)');
$db->exec('CREATE TABLE expense_exp (exp_ID INTEGER PRIMARY KEY, exp_ecat_ID INTEGER)');
$db->exec('CREATE TABLE expense_budget_ebud (ebud_ecat_ID INTEGER, ebud_FYID INTEGER, ebud_Amount NUMERIC, PRIMARY KEY (ebud_ecat_ID, ebud_FYID))');
$db->exec('CREATE TABLE finance_audit_faud (faud_ID INTEGER PRIMARY KEY AUTOINCREMENT, faud_Date TEXT, faud_ActorPerID INTEGER, faud_Action TEXT, faud_EntityType TEXT, faud_EntityId TEXT, faud_Before TEXT, faud_After TEXT)');
$db->exec("INSERT INTO expense_category_ecat (ecat_ID, ecat_Name) VALUES (1, 'Food'), (2, 'Office'), (3, 'Events'), (4, 'Empty')");

$service = new ExpenseBudgetService();
Assert::same([], $service->forYear(30));

// Reading the audit table back needs the actor lock to pass; the system actor (0) skips it.
$service->save(30, [1 => '500', 2 => '', 3 => '12.5'], 0);
Assert::same([1 => '500.00', 3 => '12.50'], $service->forYear(30));

$service->save(30, [1 => '', 3 => '0'], 0);
Assert::same([3 => '0.00'], $service->forYear(30));

Assert::exception(fn () => $service->save(30, [1 => 'abc'], 0), ExpenseValidationException::class);
Assert::exception(fn () => $service->save(30, [1 => '-5'], 0), ExpenseValidationException::class);
Assert::same([3 => '0.00'], $service->forYear(30));

// Unknown categories are ignored.
$service->save(30, [99 => '10'], 0);
Assert::same([3 => '0.00'], $service->forYear(30));

// Copy fills only categories with no amount this year.
$service->save(29, [1 => '400', 2 => '300', 3 => '200'], 0);
Assert::same(2, $service->copyLastYear(30, 0));
Assert::same([1 => '400.00', 2 => '300.00', 3 => '0.00'], $service->forYear(30));
Assert::same(0, $service->copyLastYear(30, 0));

$actions = $db->query('SELECT faud_Action FROM finance_audit_faud ORDER BY faud_ID')->fetchAll(PDO::FETCH_COLUMN);
Assert::same(['budget.update', 'budget.update', 'budget.update', 'budget.copy'], $actions);

// Deleting a category with budgets records the removed amount per fiscal year in finance history.
$categories = new ExpenseCategoryService();
$categories->delete(3, 0);
Assert::same([1 => '400.00', 2 => '300.00'], $service->forYear(29));
Assert::same([1 => '400.00', 2 => '300.00'], $service->forYear(30));

$deletedAudits = $db->query('SELECT faud_Action, faud_EntityId, faud_Before, faud_After FROM finance_audit_faud ORDER BY faud_ID DESC LIMIT 2')->fetchAll(PDO::FETCH_ASSOC);
Assert::same([
    ['faud_Action' => 'budget.update', 'faud_EntityId' => '30', 'faud_Before' => '{"amounts":{"3":"0.00"}}', 'faud_After' => '{"amounts":{"3":null}}'],
    ['faud_Action' => 'budget.update', 'faud_EntityId' => '29', 'faud_Before' => '{"amounts":{"3":"200.00"}}', 'faud_After' => '{"amounts":{"3":null}}'],
], $deletedAudits);

// Deleting a category with no budgets writes no budget audit row.
$countBefore = (int) $db->query('SELECT COUNT(*) FROM finance_audit_faud')->fetchColumn();
$categories->delete(4, 0);
Assert::same($countBefore, (int) $db->query('SELECT COUNT(*) FROM finance_audit_faud')->fetchColumn());
