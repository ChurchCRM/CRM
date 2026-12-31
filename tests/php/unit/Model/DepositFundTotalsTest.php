<?php

declare(strict_types=1);

use ChurchCRM\model\ChurchCRM\Deposit;
use ChurchCRM\model\ChurchCRM\Map\DepositTableMap;
use ChurchCRM\model\ChurchCRM\Map\DonationFundTableMap;
use ChurchCRM\model\ChurchCRM\Map\PledgeTableMap;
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
$container->initDatabaseMaps(['default' => [DepositTableMap::class, DonationFundTableMap::class, PledgeTableMap::class]]);
$db = Propel::getConnection('default');
$db->exec('CREATE TABLE donationfund_fun (fun_ID INTEGER PRIMARY KEY, fun_Name TEXT)');
$db->exec('CREATE TABLE pledge_plg (plg_plgID INTEGER PRIMARY KEY, plg_depID INTEGER, plg_fundID INTEGER, plg_amount NUMERIC, plg_PledgeOrPayment TEXT, plg_method TEXT)');
$db->exec("INSERT INTO donationfund_fun VALUES (1, 'Pledges'), (2, 'Building')");
$db->exec("INSERT INTO pledge_plg VALUES (1, 5, 1, 10.25, 'Payment', 'CHECK'), (2, 5, 1, 5, 'Payment', NULL), (3, 5, 2, 7.5, 'Payment', 'CASH'), (4, 5, 2, 99, 'Pledge', NULL), (5, 6, 1, 99, 'Payment', 'CASH'), (6, 5, 2, 300, 'Payment', 'NONCASH')");

$deposit = new Deposit();
$deposit->setId(5);
$totals = [];
foreach ($deposit->getFundTotals() as $fund) {
    $totals[$fund['Name']] = (float) $fund['Total'];
}
Assert::same(['Building' => 7.5, 'Pledges' => 15.25], $totals, 'A gift in kind is property, not money in the deposit');
