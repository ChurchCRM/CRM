<?php

declare(strict_types=1);

use ChurchCRM\Bootstrapper;
use ChurchCRM\model\ChurchCRM\Map\VersionTableMap;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
preg_match('/host=([^;]+)/', $dsn, $host);
preg_match('/port=(\d+)/', $dsn, $port);

$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$name = 'pdo_connection_' . bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `$name`");
$connections = static fn (): int => (int) $admin
    ->query("SELECT COUNT(*) FROM information_schema.processlist WHERE db = '$name'")
    ->fetchColumn();

try {
    Bootstrapper::init($host[1], $port[1] ?? null, $user, $password, $name, '', false, [], installedByWizard: true);
    Assert::same(1, $connections(), 'bootstrap opens one database connection');

    $connection = Propel::getWriteConnection(VersionTableMap::DATABASE_NAME);
    Assert::same($connection, Propel::getReadConnection(VersionTableMap::DATABASE_NAME));
    Assert::same('mysql', $connection->getAttribute(PDO::ATTR_DRIVER_NAME));
    Assert::same($name, $connection->query('SELECT DATABASE()')->fetchColumn());
    Assert::same('utf8mb4', $connection->query('SELECT @@character_set_connection')->fetchColumn());

    Assert::same(1, $connections(), 'reads and writes reuse the bootstrapped PDO connection');
} finally {
    unset($connection);
    Propel::getServiceContainer()->closeConnections();
    $admin->exec("DROP DATABASE IF EXISTS `$name`");
}
