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
$schema = 'badge_count_indexes_test_' . bin2hex(random_bytes(6));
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

    $expectedIndexes = [
        'person_per' => [
            'idx_per_BirthDate' => ['per_BirthMonth', 'per_BirthDay'],
            'idx_per_NeedsReview_EnteredBy' => ['per_NeedsReview', 'per_EnteredBy'],
        ],
        'deposit_dep' => [
            'idx_dep_Closed' => ['dep_Closed'],
        ],
        'event_attend' => [
            'idx_event_attend_checkout_checkin' => ['checkout_date', 'checkin_date'],
        ],
        'note_nte' => [
            'idx_nte_EnteredBy' => ['nte_EnteredBy'],
            'idx_nte_EditedBy' => ['nte_EditedBy'],
        ],
    ];

    $indexColumns = static function (string $table, string $indexName) use ($connection): array {
        $stmt = $connection->prepare(
            'SELECT COLUMN_NAME FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?
             ORDER BY SEQ_IN_INDEX'
        );
        $stmt->execute([$table, $indexName]);

        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    };

    // Put the tables back to the pre-7.9.3 shape.
    foreach ($expectedIndexes as $table => $indexes) {
        foreach (array_keys($indexes) as $indexName) {
            Assert::same($indexes[$indexName], $indexColumns($table, $indexName));
            $connection->exec("ALTER TABLE `$table` DROP INDEX `$indexName`");
            Assert::same([], $indexColumns($table, $indexName));
        }
    }

    $upgradePath = '/mysql/upgrade/7.9.3-badge-count-indexes.sql';
    $manifest = json_decode((string) file_get_contents(APP_ROOT . '/mysql/upgrade.json'), true, flags: JSON_THROW_ON_ERROR);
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

    $definitions = [];
    foreach ($expectedIndexes as $table => $indexes) {
        foreach ($indexes as $indexName => $columns) {
            Assert::same($columns, $indexColumns($table, $indexName));
        }
        $definitions[$table] = $connection->query("SHOW CREATE TABLE `$table`")->fetchColumn(1);
    }

    // Running the upgrade a second time leaves every table definition unchanged.
    $upgrade();
    foreach (array_keys($expectedIndexes) as $table) {
        Assert::same($definitions[$table], $connection->query("SHOW CREATE TABLE `$table`")->fetchColumn(1));
    }
} finally {
    $container->closeConnections();
    $admin->exec("DROP DATABASE `$schema`");
}
