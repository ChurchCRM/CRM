<?php

declare(strict_types=1);

use ChurchCRM\model\ChurchCRM\GroupPropMasterQuery;
use ChurchCRM\model\ChurchCRM\Map\GroupPropMasterTableMap;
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
$container->initDatabaseMaps(['default' => [GroupPropMasterTableMap::class]]);
$db = Propel::getConnection('default');
$db->exec('CREATE TABLE groupprop_master (grp_ID INTEGER, prop_ID INTEGER, prop_Field TEXT, prop_Name TEXT, prop_Description TEXT, type_ID INTEGER, prop_Special INTEGER, prop_PersonDisplay TEXT, prop_pk INTEGER PRIMARY KEY)');
$db->exec("INSERT INTO groupprop_master VALUES (1, 1, 'c1', 'A', '', 1, NULL, 'false', NULL), (1, 2, 'c2', 'B', '', 1, NULL, 'false', NULL), (2, 1, 'c1', 'C', '', 1, NULL, 'false', NULL)");

// Every row loads as its own object.
$names = [];
foreach (GroupPropMasterQuery::create()->filterByGrpId(1)->orderByPropId()->find() as $property) {
    $names[] = $property->getName();
}
Assert::same(['A', 'B'], $names);

// Deleting a group deletes its property definitions.
Assert::same(2, GroupPropMasterQuery::create()->filterByGrpId(1)->delete());
Assert::same([2], array_map(intval(...), $db->query('SELECT grp_ID FROM groupprop_master')->fetchAll(PDO::FETCH_COLUMN)));
