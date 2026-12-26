<?php

declare(strict_types=1);

use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\SQLUtils;
use Monolog\Handler\TestHandler;
use Monolog\Level;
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
$schemas = ['legacy' => 'note_keys_legacy_' . $suffix, 'install' => 'note_keys_install_' . $suffix];

try {
    $db = [];
    foreach ($schemas as $key => $schema) {
        $admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $db[$key] = new PDO($dsn . ';dbname=' . $schema . ';charset=utf8mb4', $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }
    $legacy = $db['legacy'];
    SQLUtils::sqlImport(dirname(__DIR__) . '/fixtures/Install-7.8.8.sql', $legacy);
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $db['install']);

    // The same valid records in both databases: family 10, people 20 and 21, groups 30 and 31.
    foreach ($db as $connection) {
        $connection->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered) VALUES (10, 'Keys', NOW())");
        $connection->exec("INSERT INTO person_per (per_ID, per_FirstName, per_fam_ID, per_DateEntered) VALUES (20, 'Member', 10, NOW()), (21, 'Other', " . ($connection === $legacy ? '0' : 'NULL') . ", NOW())");
        $connection->exec("INSERT INTO group_grp (grp_ID, grp_Name) VALUES (30, 'Choir'), (31, 'Ushers')");
        $connection->exec('INSERT INTO person2group2role_p2g2r (p2g2r_per_ID, p2g2r_grp_ID, p2g2r_rle_ID) VALUES (20, 30, 1), (21, 31, 1)');
        $connection->exec("INSERT INTO groupprop_master (grp_ID, prop_ID, prop_Field, prop_Name) VALUES (30, 1, 'c1', 'Check-in')");
    }
    $db['install']->exec("INSERT INTO note_nte (nte_ID, nte_per_ID, nte_Text, nte_DateEntered, nte_Type) VALUES (1, 20, 'Person note', NOW(), 'note')");
    $db['install']->exec("INSERT INTO note_nte (nte_ID, nte_fam_ID, nte_Text, nte_DateEntered, nte_Type) VALUES (2, 10, 'Family note', NOW(), 'note')");

    // A long-upgraded database: owners of 0, and references to rows deleted without the application.
    $legacy->exec('INSERT INTO person2group2role_p2g2r (p2g2r_per_ID, p2g2r_grp_ID, p2g2r_rle_ID) VALUES (99, 30, 1), (20, 98, 1)');
    $legacy->exec("INSERT INTO groupprop_master (grp_ID, prop_ID, prop_Field, prop_Name) VALUES (98, 1, 'c1', 'Deleted group field')");
    $legacy->exec('CREATE TABLE groupprop_30 (per_ID mediumint(8) unsigned NOT NULL DEFAULT 0, c1 date DEFAULT NULL)');
    $legacy->exec('INSERT INTO groupprop_30 (per_ID) VALUES (20), (99)');
    $legacy->exec('CREATE TABLE groupprop_98 (per_ID mediumint(8) unsigned NOT NULL DEFAULT 0)');
    $legacy->exec("INSERT INTO note_nte (nte_ID, nte_per_ID, nte_fam_ID, nte_Text, nte_DateEntered, nte_Type) VALUES
        (1, 20, 0, 'Person note', NOW(), 'note'),
        (2, 0, 10, 'Family note', NOW(), 'note'),
        (3, 99, 0, 'Created', NOW(), 'create'),
        (4, 0, 97, 'Updated', NOW(), 'edit'),
        (5, 99, 0, 'Pastoral visit', NOW(), 'note'),
        (6, 0, 97, 'Legacy family note', NOW(), NULL),
        (7, 99, 10, 'Confirmed', NOW(), 'verify'),
        (8, 0, 0, 'Note with no owner', NOW(), 'note')");

    $snapshot = static fn (PDO $connection): array => [
        'memberships' => $connection->query('SELECT p2g2r_per_ID, p2g2r_grp_ID FROM person2group2role_p2g2r ORDER BY 1, 2')->fetchAll(PDO::FETCH_NUM),
        'definitions' => $connection->query('SELECT grp_ID, prop_Name FROM groupprop_master ORDER BY 1')->fetchAll(PDO::FETCH_NUM),
        'notes' => $connection->query('SELECT nte_ID, nte_per_ID, nte_fam_ID, nte_Text FROM note_nte ORDER BY 1')->fetchAll(PDO::FETCH_NUM),
    ];
    $before = $snapshot($legacy);

    // The report runs first and changes nothing.
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $schemas['legacy'] . ';charset=utf8mb4', 'user' => $user, 'password' => $password]);
    $container = Propel::getServiceContainer();
    $container->setAdapterClass('default', 'mysql');
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    $log = new TestHandler();
    (new ReflectionProperty(LoggerUtils::class, 'appLogger'))->setValue(null, new Logger('test', [$log]));
    require APP_ROOT . '/mysql/upgrade/7.9.1-membership-note-foreign-keys-report.php';

    Assert::same($before, $snapshot($legacy), 'The report changes nothing');
    $counts = array_values(array_filter($log->getRecords(), static fn ($record): bool => str_contains($record->message, 'references found')))[0]->context;
    Assert::same([
        'membershipsWithMissingPerson' => 1,
        'membershipsWithMissingGroup' => 1,
        'propertyDefinitionsWithMissingGroup' => 1,
        'notesWithPersonZero' => 4,
        'notesWithFamilyZero' => 4,
        'notesWithNoOwner' => 1,
        'notesWithMissingPerson' => 3,
        'notesWithMissingFamily' => 2,
        'automaticNotesToRemove' => 2,
        'notesToKeepWithoutOwner' => 3,
    ], $counts);
    $warnings = array_map(static fn ($record): string => $record->message, array_filter($log->getRecords(), static fn ($record): bool => $record->level === Level::Warning));
    $warned = static fn (string $text): bool => array_filter($warnings, static fn (string $message): bool => str_contains($message, $text)) !== [];
    Assert::true($warned('note 5 (type note) belongs to person 99'));
    Assert::true($warned('UPDATE note_nte SET nte_per_ID = <id> WHERE nte_ID = 5'));
    Assert::true($warned('note 6 (type none) belongs to family 97'));
    Assert::true($warned('note 7 (type verify) belongs to person 99'));
    Assert::true($warned('table groupprop_98 belongs to no group'));
    Assert::true($warned('groupprop_30 has 1 row(s)'));
    Assert::true($log->hasInfoThatContains('removing the membership of person 99 in group 30: the person no longer exists'));
    Assert::true($log->hasInfoThatContains('removing the membership of person 20 in group 98: the group no longer exists'));

    $upgrade = static fn () => SQLUtils::sqlImport(APP_ROOT . '/mysql/upgrade/7.9.1-membership-note-foreign-keys.sql', $legacy);
    $upgrade();
    $repaired = [
        'memberships' => [[20, 30], [21, 31]],
        'definitions' => [[30, 'Check-in']],
        'notes' => [
            [1, 20, null, 'Person note'],
            [2, null, 10, 'Family note'],
            [5, null, null, 'Pastoral visit'],
            [6, null, null, 'Legacy family note'],
            [7, null, 10, 'Confirmed'],
            [8, null, null, 'Note with no owner'],
        ],
    ];
    $normalize = static fn (array $snapshot): array => array_map(
        static fn (array $rows): array => array_map(static fn (array $row): array => array_map(static fn ($value) => is_numeric($value) ? (int) $value : $value, $row), $rows),
        $snapshot,
    );
    Assert::same($repaired, $normalize($snapshot($legacy)), 'Removes what deletion removes and keeps every other note');

    $upgrade();
    Assert::same($repaired, $normalize($snapshot($legacy)), 'A second run changes nothing');

    $shape = static function (PDO $connection): array {
        $tables = "('note_nte', 'person2group2role_p2g2r', 'groupprop_master')";
        return [
            'columns' => $connection->query(
                "SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN $tables
                   AND COLUMN_NAME IN ('nte_per_ID', 'nte_fam_ID', 'p2g2r_per_ID', 'p2g2r_grp_ID', 'grp_ID')
                 ORDER BY 1, 2"
            )->fetchAll(PDO::FETCH_NUM),
            'foreignKeys' => $connection->query(
                "SELECT r.TABLE_NAME, r.CONSTRAINT_NAME, k.COLUMN_NAME, r.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE
                 FROM information_schema.REFERENTIAL_CONSTRAINTS r
                 JOIN information_schema.KEY_COLUMN_USAGE k
                   ON k.CONSTRAINT_SCHEMA = r.CONSTRAINT_SCHEMA AND k.CONSTRAINT_NAME = r.CONSTRAINT_NAME AND k.TABLE_NAME = r.TABLE_NAME
                 WHERE r.CONSTRAINT_SCHEMA = DATABASE() AND r.TABLE_NAME IN $tables
                 ORDER BY 1, 2"
            )->fetchAll(PDO::FETCH_NUM),
            'indexes' => $connection->query(
                "SELECT TABLE_NAME, INDEX_NAME, COLUMN_NAME FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN $tables
                   AND INDEX_NAME IN ('person2group2role_p2g2r_grp_idx', 'groupprop_master_grp_idx', 'idx_nte_per_ID', 'idx_nte_fam_ID')
                 ORDER BY 1, 2"
            )->fetchAll(PDO::FETCH_NUM),
        ];
    };
    $installShape = $shape($db['install']);
    Assert::same($installShape, $shape($legacy), 'The upgrade gives the same columns, keys and indexes as a new install');
    Assert::same([
        ['groupprop_master', 'fk_groupprop_master_group', 'grp_ID', 'group_grp', 'grp_ID', 'CASCADE'],
        ['note_nte', 'fk_nte_family', 'nte_fam_ID', 'family_fam', 'fam_ID', 'RESTRICT'],
        ['note_nte', 'fk_nte_person', 'nte_per_ID', 'person_per', 'per_ID', 'RESTRICT'],
        ['person2group2role_p2g2r', 'fk_p2g2r_group', 'p2g2r_grp_ID', 'group_grp', 'grp_ID', 'CASCADE'],
        ['person2group2role_p2g2r', 'fk_p2g2r_person', 'p2g2r_per_ID', 'person_per', 'per_ID', 'CASCADE'],
    ], $installShape['foreignKeys']);

    $refused = static function (PDO $connection, string $sql, int $code, string $message): void {
        $error = Assert::exception(static fn (): int|false => $connection->exec($sql), PDOException::class, null);
        Assert::same($code, $error->errorInfo[1], $message);
    };
    $count = static fn (PDO $connection, string $sql): int => (int) $connection->query($sql)->fetchColumn();
    foreach ($db as $name => $connection) {
        $refused($connection, 'INSERT INTO person2group2role_p2g2r (p2g2r_per_ID, p2g2r_grp_ID) VALUES (99, 30)', 1452, "$name: a membership needs its person");
        $refused($connection, 'INSERT INTO person2group2role_p2g2r (p2g2r_per_ID, p2g2r_grp_ID) VALUES (20, 98)', 1452, "$name: a membership needs its group");
        $refused($connection, 'UPDATE person2group2role_p2g2r SET p2g2r_grp_ID = 98 WHERE p2g2r_per_ID = 20', 1452, "$name: a membership cannot move to a missing group");
        $refused($connection, "INSERT INTO groupprop_master (grp_ID, prop_ID, prop_Field) VALUES (98, 2, 'c2')", 1452, "$name: a property definition needs its group");
        $refused($connection, "INSERT INTO note_nte (nte_per_ID, nte_Text, nte_DateEntered) VALUES (99, 'x', NOW())", 1452, "$name: a note needs its person");
        $refused($connection, "INSERT INTO note_nte (nte_per_ID, nte_Text, nte_DateEntered) VALUES (0, 'x', NOW())", 1452, "$name: 0 is not an owner");
        $refused($connection, "INSERT INTO note_nte (nte_fam_ID, nte_Text, nte_DateEntered) VALUES (97, 'x', NOW())", 1452, "$name: a note needs its family");
        $refused($connection, 'UPDATE note_nte SET nte_fam_ID = 97 WHERE nte_ID = 1', 1452, "$name: a note cannot move to a missing family");

        $refused($connection, 'DELETE FROM person_per WHERE per_ID = 20', 1451, "$name: a person with notes stays");
        $refused($connection, 'DELETE FROM family_fam WHERE fam_ID = 10', 1451, "$name: a family with notes stays");
        Assert::same(1, $count($connection, 'SELECT COUNT(*) FROM note_nte WHERE nte_ID = 1 AND nte_per_ID = 20'), "$name: the note keeps its person");

        $connection->exec('DELETE FROM person_per WHERE per_ID = 21');
        Assert::same(0, $count($connection, 'SELECT COUNT(*) FROM person2group2role_p2g2r WHERE p2g2r_per_ID = 21'), "$name: memberships go with their person");
        $connection->exec('DELETE FROM group_grp WHERE grp_ID = 30');
        Assert::same(0, $count($connection, 'SELECT COUNT(*) FROM person2group2role_p2g2r WHERE p2g2r_grp_ID = 30'), "$name: memberships go with their group");
        Assert::same(0, $count($connection, 'SELECT COUNT(*) FROM groupprop_master WHERE grp_ID = 30'), "$name: property definitions go with their group");
    }
} finally {
    $legacy = null;
    $db = [];
    foreach ($schemas as $schema) {
        $admin->exec("DROP DATABASE IF EXISTS `$schema`");
    }
}
