<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password);
$schema = 'external_id_test_' . bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$container = Propel::getServiceContainer();

try {
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $schema . ';charset=utf8mb4', 'user' => $user, 'password' => $password,
        // The app drops this mode on every connection; MySQL enables it by default.
        'settings' => ['queries' => ["SET sql_mode=(SELECT REPLACE(@@sql_mode,'ONLY_FULL_GROUP_BY',''))"]]]);
    $container->setAdapterClass('default', 'mysql');
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';

    $connection = Propel::getWriteConnection('default');
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $connection);
    SystemURLs::init('', [], APP_ROOT);
    SystemConfig::init(ConfigQuery::create()->find());
    $_SESSION = [];

    $connection->exec('ALTER TABLE person_per DROP INDEX idx_per_ExternalID, DROP COLUMN per_ExternalID');
    $insert = $connection->prepare('INSERT INTO person_per (per_FirstName, per_LastName, per_Email, per_DateEntered) VALUES (?, ?, ?, NOW())');
    $connection->beginTransaction();
    for ($i = 1; $i <= 500; $i++) {
        $insert->execute(["First$i", "Last$i", "person$i@example.org"]);
    }
    $connection->commit();

    $readPeople = static fn (): array => $connection->query('SELECT * FROM person_per ORDER BY per_ID')->fetchAll(PDO::FETCH_ASSOC);
    $column = static fn (): array => $connection->query("SELECT DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'person_per' AND COLUMN_NAME = 'per_ExternalID'")->fetchAll(PDO::FETCH_ASSOC);
    $indexes = static fn (): array => $connection->query("SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'person_per' AND COLUMN_NAME = 'per_ExternalID'")->fetchAll(PDO::FETCH_ASSOC);

    $before = $readPeople();
    Assert::count(501, $before);
    Assert::same([], $column());

    $upgradePath = '/mysql/upgrade/7.9.0-person-external-id.sql';
    $manifest = json_decode(file_get_contents(APP_ROOT . '/mysql/upgrade.json'), true, flags: JSON_THROW_ON_ERROR);
    // The step that lands on the script's own version owns it, whatever that step is
    // named: the release-start bump renames steps, so never key this on a step name.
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

    $upgraded = $readPeople();
    Assert::same(array_fill(0, count($before), null), array_column($upgraded, 'per_ExternalID'));
    Assert::same($before, array_map(static function (array $row): array {
        unset($row['per_ExternalID']);
        return $row;
    }, $upgraded));

    [$definition] = $column();
    Assert::same(['varchar', 50, 'YES'], [strtolower($definition['DATA_TYPE']), (int) $definition['CHARACTER_MAXIMUM_LENGTH'], $definition['IS_NULLABLE']]);
    // MariaDB reports a NULL default as the string 'NULL'; MySQL reports SQL NULL.
    Assert::true(in_array($definition['COLUMN_DEFAULT'], [null, 'NULL'], true));
    Assert::equal([['INDEX_NAME' => 'idx_per_ExternalID', 'NON_UNIQUE' => 1, 'SEQ_IN_INDEX' => 1]], array_map(static fn (array $index): array => [
        'INDEX_NAME' => $index['INDEX_NAME'], 'NON_UNIQUE' => (int) $index['NON_UNIQUE'], 'SEQ_IN_INDEX' => (int) $index['SEQ_IN_INDEX'],
    ], $indexes()));

    $tableDefinition = $connection->query('SHOW CREATE TABLE person_per')->fetchColumn(1);
    $upgrade();
    Assert::same($tableDefinition, $connection->query('SHOW CREATE TABLE person_per')->fetchColumn(1));
    Assert::same($upgraded, $readPeople());

    $person = (new Person())->fromArray(['FirstName' => 'External', 'LastName' => 'Member', 'DateEntered' => new DateTime(), 'ExternalId' => 'M-0042']);
    $person->save();
    $existing = PersonQuery::create()->findPk(2);
    $existing->setExternalId('M-0001');
    $existing->save();
    Propel::disableInstancePooling();
    Assert::same('M-0042', PersonQuery::create()->findPk($person->getId())->getExternalId());
    Assert::same($person->getId(), PersonQuery::create()->findOneByExternalId('M-0042')->getId());
    Assert::same('First1', PersonQuery::create()->findOneByExternalId('M-0001')->getFirstName());
} finally {
    $container->closeConnections();
    $admin->exec("DROP DATABASE `$schema`");
}
