<?php

declare(strict_types=1);

use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password);
$schema = 'person_envelope_test_' . bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$container = Propel::getServiceContainer();

try {
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $schema . ';charset=utf8mb4', 'user' => $user, 'password' => $password,
        'settings' => ['queries' => ["SET sql_mode=(SELECT REPLACE(@@sql_mode,'ONLY_FULL_GROUP_BY',''))"]]]);
    $container->setAdapterClass('default', 'mysql');
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';

    $connection = Propel::getWriteConnection('default');
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $connection);

    // Install.sql already has the widened column. Put the table back to the 7.9.0 shape,
    // including a number that fits in smallint unsigned and a NULL (no envelope).
    $connection->exec('ALTER TABLE person_per DROP INDEX idx_per_Envelope');
    $connection->exec('ALTER TABLE person_per MODIFY COLUMN per_Envelope smallint(5) unsigned default NULL');
    $connection->exec('UPDATE person_per SET per_Envelope = 42000 WHERE per_ID = 1');
    $connection->exec("INSERT INTO person_per (per_FirstName, per_LastName, per_DateEntered, per_Envelope) VALUES ('Ada', 'Giver', NOW(), NULL)");

    $column = static fn (): array => $connection->query("SELECT DATA_TYPE, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'person_per' AND COLUMN_NAME = 'per_Envelope'")->fetch(PDO::FETCH_ASSOC);
    $indexes = static fn (): array => $connection->query("SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'person_per' AND INDEX_NAME = 'idx_per_Envelope'")->fetchAll(PDO::FETCH_ASSOC);
    $stored = static fn (): array => $connection->query('SELECT per_ID, per_Envelope FROM person_per ORDER BY per_ID')->fetchAll(PDO::FETCH_ASSOC);

    $before = $column();
    Assert::same('smallint', strtolower((string) $before['DATA_TYPE']));
    Assert::same([['per_ID' => 1, 'per_Envelope' => 42000], ['per_ID' => 2, 'per_Envelope' => null]], array_map(
        static fn (array $row): array => ['per_ID' => (int) $row['per_ID'], 'per_Envelope' => $row['per_Envelope'] === null ? null : (int) $row['per_Envelope']],
        $stored()
    ));

    $upgradePath = '/mysql/upgrade/7.9.1-person-envelope.sql';
    $manifest = json_decode(file_get_contents(APP_ROOT . '/mysql/upgrade.json'), true, flags: JSON_THROW_ON_ERROR);
    preg_match('~/mysql/upgrade/(\d+\.\d+\.\d+)-~', $upgradePath, $versionMatch);
    $stepScripts = [];
    foreach ($manifest as $step) {
        if (($step['dbVersion'] ?? null) === $versionMatch[1]) {
            $stepScripts = $step['scripts'];
            break;
        }
    }
    Assert::contains($upgradePath, $stepScripts);

    $upgrade = static fn () => SQLUtils::sqlImport(APP_ROOT . $upgradePath, $connection);
    $upgrade();

    $widened = $column();
    Assert::same('mediumint', strtolower((string) $widened['DATA_TYPE']));
    Assert::false(str_contains(strtolower((string) $widened['COLUMN_TYPE']), 'unsigned'));
    Assert::same('YES', $widened['IS_NULLABLE']);
    Assert::true(in_array($widened['COLUMN_DEFAULT'], [null, 'NULL'], true));
    Assert::equal([['INDEX_NAME' => 'idx_per_Envelope', 'NON_UNIQUE' => 1, 'SEQ_IN_INDEX' => 1]], array_map(static fn (array $index): array => [
        'INDEX_NAME' => $index['INDEX_NAME'], 'NON_UNIQUE' => (int) $index['NON_UNIQUE'], 'SEQ_IN_INDEX' => (int) $index['SEQ_IN_INDEX'],
    ], $indexes()));
    Assert::same([['per_ID' => 1, 'per_Envelope' => 42000], ['per_ID' => 2, 'per_Envelope' => null]], array_map(
        static fn (array $row): array => ['per_ID' => (int) $row['per_ID'], 'per_Envelope' => $row['per_Envelope'] === null ? null : (int) $row['per_Envelope']],
        $stored()
    ));

    $tableDefinition = $connection->query('SHOW CREATE TABLE person_per')->fetchColumn(1);
    $upgrade();
    Assert::same($tableDefinition, $connection->query('SHOW CREATE TABLE person_per')->fetchColumn(1));

    $connection->exec('UPDATE person_per SET per_Envelope = 100000 WHERE per_ID = 2');
    Assert::same(100000, (int) $connection->query('SELECT per_Envelope FROM person_per WHERE per_ID = 2')->fetchColumn());
} finally {
    $container->closeConnections();
    $admin->exec("DROP DATABASE `$schema`");
}
