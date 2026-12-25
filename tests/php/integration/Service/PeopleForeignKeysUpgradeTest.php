<?php

declare(strict_types=1);

use ChurchCRM\Service\UpgradeDataRepairRequiredException;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\SQLUtils;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$suffix = bin2hex(random_bytes(6));
$schemas = ['legacy' => 'people_keys_legacy_' . $suffix, 'install' => 'people_keys_install_' . $suffix];

try {
    $db = [];
    foreach ($schemas as $key => $schema) {
        $admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $db[$key] = new PDO($dsn . ';dbname=' . $schema, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }
    $legacy = $db['legacy'];
    SQLUtils::sqlImport(dirname(__DIR__) . '/fixtures/Install-7.8.8.sql', $legacy);
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $db['install']);

    foreach ($db as $connection) {
        $connection->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered) VALUES (10, 'Keys', NOW())");
        $connection->exec("INSERT INTO person_per (per_ID, per_FirstName, per_fam_ID, per_DateEntered) VALUES (20, 'Member', 10, NOW())");
        $connection->exec("INSERT INTO person_per (per_ID, per_FirstName, per_DateEntered) VALUES (21, 'Single', NOW())");
        $connection->exec('ALTER TABLE person_custom ADD COLUMN c1 VARCHAR(20) NULL');
        $connection->exec("INSERT INTO person_custom (per_ID, c1) VALUES (20, 'Keep me')");
        $connection->exec('INSERT INTO family_custom (fam_ID) VALUES (10)');
        $connection->exec("INSERT INTO whycame_why (why_per_ID, why_join, why_come, why_suggest, why_hearOfUs) VALUES (20, 'Join', '', '', '')");
        $connection->exec("INSERT INTO propertytype_prt (prt_ID, prt_Class, prt_Name, prt_Description) VALUES (10, 'p', 'Type', '')");
        $connection->exec("INSERT INTO property_pro (pro_ID, pro_Class, pro_prt_ID, pro_Name, pro_Description) VALUES (20, 'p', 10, 'Property', '')");
        $connection->exec("INSERT INTO record2property_r2p (r2p_pro_ID, r2p_record_ID, r2p_Value) VALUES (20, 20, 'Keep me')");
        $connection->exec("INSERT INTO user_usr (usr_per_ID, usr_UserName) VALUES (20, 'Keys')");
        $connection->exec("INSERT INTO userconfig_ucfg (ucfg_per_id, ucfg_id, ucfg_name, ucfg_value, ucfg_tooltip, ucfg_cat) VALUES (20, 10, 'bAddEvent', 'override', '', '')");
    }
    $legacy->exec('UPDATE person_per SET per_fam_ID = 99 WHERE per_ID = 21');
    $legacy->exec("INSERT INTO person_custom (per_ID, c1) VALUES (98, NULL), (99, 'Review me')");
    $legacy->exec("INSERT INTO userconfig_ucfg (ucfg_per_id, ucfg_id, ucfg_name, ucfg_value, ucfg_tooltip, ucfg_cat) VALUES (99, 10, 'bAddEvent', 'orphan', '', '')");
    $legacy->exec("UPDATE userconfig_ucfg SET ucfg_value = 'legacy default' WHERE ucfg_per_id = 0 AND ucfg_id = 10");
    $legacy->exec("INSERT INTO family_email_move_fem (fem_fam_ID, fem_per_ID, fem_Email, fem_Outcome, fem_DateMoved) VALUES (99, 99, 'historic@example.org', 'head', NOW())");

    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $schemas['legacy'], 'user' => $user, 'password' => $password]);
    $container = Propel::getServiceContainer();
    $container->setAdapterClass('default', 'mysql');
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    $log = new TestHandler();
    (new ReflectionProperty(LoggerUtils::class, 'appLogger'))->setValue(null, new Logger('test', [$log]));
    $report = static function (): void {
        require APP_ROOT . '/mysql/upgrade/7.9.3-people-foreign-keys-report.php';
    };
    Assert::exception($report, UpgradeDataRepairRequiredException::class, '%a%load any ChurchCRM page: the upgrade checks again.%a%person_per.per_fam_ID -> family_fam.fam_ID: 1 row(s), first IDs [21]%a%person_custom.per_ID -> person_per.per_ID: 1 row(s), first IDs [99]');
    Assert::same('Review me', $legacy->query('SELECT c1 FROM person_custom WHERE per_ID = 99')->fetchColumn());
    Assert::same(1, (int) $legacy->query('SELECT COUNT(*) FROM person_custom WHERE per_ID = 98')->fetchColumn());
    Assert::same(99, (int) $legacy->query('SELECT per_fam_ID FROM person_per WHERE per_ID = 21')->fetchColumn());
    $counts = [];
    foreach ($log->getRecords() as $record) {
        if (str_contains($record->message, 'reference audit')) {
            $counts[$record->context['table'] . '.' . $record->context['column']] = [$record->context['zeroCount'], $record->context['danglingCount']];
        }
    }
    Assert::same([1, 1], $counts['person_per.per_fam_ID']);
    Assert::same([0, 2], $counts['person_custom.per_ID']);
    Assert::same([2, 1], $counts['userconfig_ucfg.ucfg_per_id']);
    Assert::same([0, 1], $counts['family_email_move_fem.fem_fam_ID']);

    // An administrator reviewed the missing family and restored the custom row's owner.
    $legacy->exec('UPDATE person_per SET per_fam_ID = 0 WHERE per_ID = 21');
    $legacy->exec("INSERT INTO person_per (per_ID, per_FirstName, per_DateEntered) VALUES (99, 'Restored', NOW())");
    $report();
    $upgrade = static fn () => SQLUtils::sqlImport(APP_ROOT . '/mysql/upgrade/7.9.3-people-foreign-keys.sql', $legacy);
    $upgrade();
    $report();
    $upgrade();
    Assert::same('Review me', $legacy->query('SELECT c1 FROM person_custom WHERE per_ID = 99')->fetchColumn());
    Assert::same(0, (int) $legacy->query('SELECT COUNT(*) FROM person_custom WHERE per_ID = 98')->fetchColumn());
    Assert::same('legacy default', $legacy->query('SELECT ucfg_value FROM userconfig_default WHERE ucfg_id = 10')->fetchColumn());
    Assert::same('override', $legacy->query('SELECT ucfg_value FROM userconfig_ucfg WHERE ucfg_per_id = 20 AND ucfg_id = 10')->fetchColumn());
    Assert::same(0, (int) $legacy->query('SELECT COUNT(*) FROM userconfig_ucfg WHERE ucfg_per_id IN (0, 99)')->fetchColumn());
    Assert::same(1, (int) $legacy->query('SELECT COUNT(*) FROM family_email_move_fem WHERE fem_fam_ID = 99 AND fem_per_ID = 99')->fetchColumn());

    $shape = static fn (PDO $connection): array => $connection->query(
        "SELECT r.TABLE_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE,
                c.DATA_TYPE, c.COLUMN_TYPE LIKE '%unsigned%', c.IS_NULLABLE, p.DATA_TYPE, p.COLUMN_TYPE LIKE '%unsigned%'
         FROM information_schema.REFERENTIAL_CONSTRAINTS r
         JOIN information_schema.KEY_COLUMN_USAGE k ON k.CONSTRAINT_SCHEMA = r.CONSTRAINT_SCHEMA AND k.CONSTRAINT_NAME = r.CONSTRAINT_NAME AND k.TABLE_NAME = r.TABLE_NAME
         JOIN information_schema.COLUMNS c ON c.TABLE_SCHEMA = k.TABLE_SCHEMA AND c.TABLE_NAME = k.TABLE_NAME AND c.COLUMN_NAME = k.COLUMN_NAME
         JOIN information_schema.COLUMNS p ON p.TABLE_SCHEMA = k.REFERENCED_TABLE_SCHEMA AND p.TABLE_NAME = k.REFERENCED_TABLE_NAME AND p.COLUMN_NAME = k.REFERENCED_COLUMN_NAME
         WHERE r.CONSTRAINT_SCHEMA = DATABASE() AND r.CONSTRAINT_NAME IN ('fk_person_family', 'fk_person_custom_owner', 'fk_family_custom_owner', 'fk_why_person', 'fk_property_type', 'fk_assignment_property', 'fk_user_person', 'fk_userconfig_user') ORDER BY 1, 2"
    )->fetchAll(PDO::FETCH_NUM);
    Assert::same($shape($db['install']), $shape($legacy));
    Assert::count(8, $shape($legacy));
    foreach ($shape($legacy) as $row) {
        Assert::same('mediumint', $row[5]);
        Assert::same(1, (int) $row[6]);
        Assert::same($row[5], $row[8]);
        Assert::same(1, (int) $row[9]);
    }
    $refused = static function (PDO $connection, string $sql, int $code): void {
        $error = Assert::exception(static fn () => $connection->exec($sql), PDOException::class);
        Assert::same($code, $error->errorInfo[1], $sql);
    };
    foreach ($db as $key => $connection) {
        Assert::null($connection->query('SELECT per_fam_ID FROM person_per WHERE per_ID = 21')->fetchColumn());
        $refused($connection, 'UPDATE person_per SET per_fam_ID = 999 WHERE per_ID = 21', 1452);
        $refused($connection, "INSERT INTO person_per (per_FirstName, per_fam_ID, per_DateEntered) VALUES ('Orphan', 999, NOW())", 1452);
        $refused($connection, 'INSERT INTO person_custom (per_ID) VALUES (999)', 1452);
        $refused($connection, 'INSERT INTO family_custom (fam_ID) VALUES (999)', 1452);
        $refused($connection, "INSERT INTO whycame_why (why_per_ID, why_join, why_come, why_suggest, why_hearOfUs) VALUES (999, '', '', '', '')", 1452);
        $refused($connection, "INSERT INTO property_pro (pro_prt_ID, pro_Class, pro_Name, pro_Description) VALUES (999, 'p', 'Orphan', '')", 1452);
        $refused($connection, "INSERT INTO record2property_r2p (r2p_pro_ID, r2p_record_ID, r2p_Value) VALUES (999, 20, '')", 1452);
        $refused($connection, "INSERT INTO user_usr (usr_per_ID, usr_UserName) VALUES (999, 'Orphan')", 1452);
        $refused($connection, "INSERT INTO userconfig_ucfg (ucfg_per_id, ucfg_id, ucfg_name, ucfg_tooltip, ucfg_cat) VALUES (999, 10, 'Orphan', '', '')", 1452);
        $refused($connection, 'DELETE FROM propertytype_prt WHERE prt_ID = 10', 1451);
        $connection->exec('DELETE FROM property_pro WHERE pro_ID = 20');
        Assert::same(0, (int) $connection->query('SELECT COUNT(*) FROM record2property_r2p WHERE r2p_pro_ID = 20')->fetchColumn());
        $connection->exec('DELETE FROM propertytype_prt WHERE prt_ID = 10');

        // #11112: each order of the membership/delete race has a parent-row lock.
        $other = new PDO($dsn . ';dbname=' . $schemas[$key], $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $connection->beginTransaction();
        $connection->exec('DELETE FROM family_fam WHERE fam_ID = 10');
        $refused($other, 'UPDATE person_per SET per_fam_ID = 10 WHERE per_ID = 21', 1205);
        $connection->commit();
        $refused($other, 'UPDATE person_per SET per_fam_ID = 10 WHERE per_ID = 21', 1452);
        Assert::null($connection->query('SELECT per_fam_ID FROM person_per WHERE per_ID = 20')->fetchColumn());
        Assert::same(0, (int) $connection->query('SELECT COUNT(*) FROM family_custom WHERE fam_ID = 10')->fetchColumn());
        $connection->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered) VALUES (70000, 'Large ID', NOW())");
        $connection->beginTransaction();
        $connection->exec('UPDATE person_per SET per_fam_ID = 70000 WHERE per_ID = 21');
        $refused($other, 'DELETE FROM family_fam WHERE fam_ID = 70000', 1205);
        $connection->commit();
        $other->exec('DELETE FROM family_fam WHERE fam_ID = 70000');
        Assert::null($connection->query('SELECT per_fam_ID FROM person_per WHERE per_ID = 21')->fetchColumn());

        $connection->exec('DELETE FROM person_per WHERE per_ID = 20');
        foreach (['person_custom' => 'per_ID', 'whycame_why' => 'why_per_ID', 'user_usr' => 'usr_per_ID', 'userconfig_ucfg' => 'ucfg_per_id'] as $table => $column) {
            Assert::same(0, (int) $connection->query("SELECT COUNT(*) FROM `$table` WHERE `$column` = 20")->fetchColumn());
        }
    }
} finally {
    Propel::getServiceContainer()->closeConnections();
    foreach ($schemas as $schema) {
        $admin->exec("DROP DATABASE IF EXISTS `$schema`");
    }
}
