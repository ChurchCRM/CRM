<?php

declare(strict_types=1);

/**
 * getDBVersion() reads version_ver once per request; resetCache() re-reads.
 */

use ChurchCRM\Utils\VersionUtils;
use Propel\Runtime\Adapter\Pdo\SqliteAdapter;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$container = Propel::getServiceContainer();
$container->setAdapterClass('default', SqliteAdapter::class);
$manager = new ConnectionManagerSingle('default');
$manager->setConfiguration([
    'dsn' => 'sqlite::memory:',
    'user' => '',
    'password' => '',
]);
$container->setConnectionManager($manager);
$container->setDefaultDatasource('default');

$connection = Propel::getConnection('default');
$connection->exec('CREATE TABLE version_ver (ver_ID INTEGER, ver_version TEXT)');
$connection->exec("INSERT INTO version_ver VALUES (1, '7.8.0')");

VersionUtils::resetCache();
Assert::same('7.8.0', VersionUtils::getDBVersion());

$connection->exec("INSERT INTO version_ver VALUES (2, '7.8.1')");
Assert::same('7.8.0', VersionUtils::getDBVersion(), 'cached for the request');

Assert::same('7.8.1', VersionUtils::getDBVersion(true), 'readiness checks read the current version');
Assert::same('7.8.1', VersionUtils::getDBVersion(), 'the refreshed version replaces the cached value');

$connection->exec("INSERT INTO version_ver VALUES (3, '7.8.2')");
VersionUtils::resetCache();
Assert::same('7.8.2', VersionUtils::getDBVersion(), 'resetCache() re-reads the table');
