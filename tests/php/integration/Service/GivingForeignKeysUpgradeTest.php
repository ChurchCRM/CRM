<?php

declare(strict_types=1);

use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\Connection\ConnectionWrapper;
use Propel\Runtime\Connection\PdoConnection;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'giving_fk_test_' . bin2hex(random_bytes(6));
$log = tempnam(sys_get_temp_dir(), 'giving-fk-audit-');
$previousLog = ini_set('error_log', $log);
$admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

try {
    $connection = new PDO($dsn . ';dbname=' . $schema . ';charset=utf8mb4', $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $connection);
    $upgradePath = '/mysql/upgrade/7.9.3-giving-foreign-keys.php';
    // UpgradeService hands scripts a Propel connection, whose results are not PDOStatements.
    $propel = new ConnectionWrapper(new PdoConnection($dsn . ';dbname=' . $schema . ';charset=utf8mb4', $user, $password));
    $upgrade = static function () use ($propel, $upgradePath): void {
        $connection = $propel;
        require APP_ROOT . $upgradePath;
    };
    $manifest = json_decode(file_get_contents(APP_ROOT . '/mysql/upgrade.json'), true, flags: JSON_THROW_ON_ERROR);
    Assert::contains($upgradePath, $manifest['current']['scripts']);
    Assert::contains('7.9.2', $manifest['current']['versions']);
    Assert::same('7.9.3', $manifest['current']['dbVersion']);

    $constraints = static fn (): array => $connection->query("SELECT r.CONSTRAINT_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE,
        c.COLUMN_TYPE, c.IS_NULLABLE FROM information_schema.REFERENTIAL_CONSTRAINTS r
        JOIN information_schema.KEY_COLUMN_USAGE k USING (CONSTRAINT_SCHEMA, TABLE_NAME, CONSTRAINT_NAME)
        JOIN information_schema.COLUMNS c ON c.TABLE_SCHEMA = k.TABLE_SCHEMA AND c.TABLE_NAME = k.TABLE_NAME AND c.COLUMN_NAME = k.COLUMN_NAME
        WHERE r.CONSTRAINT_SCHEMA = DATABASE() AND r.TABLE_NAME IN ('pledge_plg', 'pledge_denominations_pdem') ORDER BY r.CONSTRAINT_NAME")->fetchAll(PDO::FETCH_ASSOC);
    $fresh = $constraints();
    Assert::count(5, $fresh);
    foreach ($fresh as $constraint) {
        Assert::same('RESTRICT', $constraint['DELETE_RULE']);
        Assert::same('YES', $constraint['IS_NULLABLE']);
        $type = $connection->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "
            . $connection->quote($constraint['REFERENCED_TABLE_NAME']) . ' AND COLUMN_NAME = ' . $connection->quote($constraint['REFERENCED_COLUMN_NAME']))->fetchColumn();
        Assert::same($type, $constraint['COLUMN_TYPE']);
    }

    $connection->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered) VALUES (100, 'Fixture household', NOW())");
    $connection->exec("INSERT INTO person_per (per_ID, per_FirstName, per_fam_ID, per_DateEntered) VALUES (100, 'Fixture donor', 100, NOW()), (101, 'Fixture individual', NULL, NOW())");
    $connection->exec("INSERT INTO deposit_dep (dep_ID, dep_Date) VALUES (100, '2024-01-01'), (101, '2024-01-02')");
    $insert = static fn (string $values) => $connection->exec('INSERT INTO pledge_plg (plg_FamID, plg_PerID, plg_fundID, plg_depID, plg_PledgeOrPayment, plg_GroupKey, plg_amount, plg_NonDeductible, plg_aut_ResultID) VALUES ' . $values);
    $insert("(100, 100, 1, 100, 'Payment', 'split', 30, 2, 77), (100, 100, 1, 100, 'Payment', 'split', 20, 0, 0), (NULL, 101, 1, NULL, 'Payment', 'individual', 10, 0, 0)");
    $connection->exec("INSERT INTO pledge_denominations_pdem (pdem_plg_GroupKey, plg_depID, pdem_denominationID, pdem_denominationQuantity) VALUES ('split', 100, 1, 2)");
    $reject = static function (callable $operation, int $code): void {
        $exception = Assert::exception($operation, PDOException::class);
        Assert::same($code, (int) $exception->errorInfo[1]);
    };
    $assertEnforced = static function () use ($connection, $reject): void {
        foreach (['plg_FamID' => 999, 'plg_PerID' => 999, 'plg_fundID' => 99, 'plg_depID' => 999] as $column => $missing) {
            $reject(fn () => $connection->exec("UPDATE pledge_plg SET $column = $missing WHERE plg_GroupKey = 'split'"), 1452);
            $reject(fn () => $connection->exec("INSERT INTO pledge_plg ($column, plg_GroupKey, plg_NonDeductible) VALUES ($missing, 'orphan', 0)"), 1452);
        }
        $reject(fn () => $connection->exec("INSERT INTO pledge_denominations_pdem (pdem_plg_GroupKey, plg_depID) VALUES ('orphan', 999)"), 1452);
        $reject(fn () => $connection->exec("UPDATE pledge_denominations_pdem SET plg_depID = 999 WHERE pdem_plg_GroupKey = 'split'"), 1452);
        foreach (['family_fam' => 'fam_ID = 100', 'person_per' => 'per_ID = 100', 'donationfund_fun' => 'fun_ID = 1', 'deposit_dep' => 'dep_ID = 100'] as $table => $condition) {
            $reject(fn () => $connection->exec("DELETE FROM $table WHERE $condition"), 1451);
        }
        $reject(fn () => $connection->exec('DELETE FROM person_per WHERE per_ID = 101'), 1451);
    };
    $assertEnforced();

    // Recreate pre-upgrade column shapes and both valid and broken legacy groups.
    foreach ($fresh as $constraint) {
        $name = $constraint['CONSTRAINT_NAME'];
        $table = $name === 'fk_pdem_deposit' ? 'pledge_denominations_pdem' : 'pledge_plg';
        $connection->exec("ALTER TABLE $table DROP FOREIGN KEY $name");
    }
    $connection->exec('ALTER TABLE pledge_plg MODIFY plg_FamID mediumint(9) DEFAULT NULL, MODIFY plg_fundID tinyint(3) unsigned DEFAULT NULL');
    $insert("(0, NULL, 1, NULL, 'Payment', 'anonymous', 25, 0, 0), (100, NULL, 1, 0, 'Pledge', 'undeposited', 50, 0, 0), (-7, 999, 255, 999, 'Payment', 'needs-repair', 15, 0, 0)");
    $connection->exec("INSERT INTO pledge_denominations_pdem (pdem_plg_GroupKey, plg_depID, pdem_denominationID) VALUES ('needs-repair', 999, 1), ('unmatched-historical', 101, 0)");
    $connection->exec("INSERT INTO finance_audit_faud (faud_Date, faud_ActorPerId, faud_Action, faud_EntityType, faud_EntityId, faud_After) VALUES (NOW(), 999, 'payment.create', 'pledge-group', 'split', '{\"amount\":50}')");
    $connection->exec("INSERT INTO canadian_receipt_cdr (cdr_Serial, cdr_FamID, cdr_Year, cdr_Kind, cdr_Origin, cdr_State, cdr_DonorName, cdr_Snapshot, cdr_GrossCents, cdr_EligibleCents, cdr_IssueDate, cdr_TemplateVersion, cdr_PreparedBy, cdr_PreparedAt) VALUES ('FK-test', 100, 2024, 'annual', 'issued', 'active', 'Fixture donor', '{\"gross\":5000}', 5000, 4800, '2024-12-31', '1', 999, NOW())");
    $connection->exec("INSERT INTO canadian_receipt_source_cdrs (cdrs_cdr_ID, cdrs_plg_ID, cdrs_GroupKey, cdrs_Cents) VALUES (1, 1, 'split', 3000)");
    $snapshot = static function () use ($connection): array {
        $tables = ['pledge_plg' => 'plg_plgID', 'pledge_denominations_pdem' => 'pdem_id', 'finance_audit_faud' => 'faud_ID', 'canadian_receipt_cdr' => 'cdr_ID', 'canadian_receipt_source_cdrs' => 'cdrs_ID'];
        $rows = [];
        foreach ($tables as $table => $id) {
            $rows[$table] = $connection->query("SELECT * FROM $table ORDER BY $id")->fetchAll(PDO::FETCH_ASSOC);
        }
        return $rows;
    };
    $before = $snapshot();
    Assert::exception($upgrade, RuntimeException::class, 'Giving foreign keys require repair.%A%DELETE FROM database_upgrade_progress WHERE target_version = \'7.9.3\' AND script_path = \'' . $upgradePath . '\'%A%');
    Assert::same($before, $snapshot());
    Assert::same([], $constraints());
    $diagnostics = file_get_contents($log);
    foreach (['pledge_plg.plg_FamID', 'pledge_plg.plg_PerID', 'pledge_plg.plg_fundID', 'pledge_plg.plg_depID', 'pledge_denominations_pdem.plg_depID', 'needs-repair', 'unmatched-historical', '1 rows with historical payment result IDs'] as $diagnostic) {
        Assert::contains($diagnostic, $diagnostics);
    }

    // Fixture evidence identifies the original household, donor, fund and deposit.
    $connection->exec("UPDATE pledge_plg SET plg_FamID = 100, plg_PerID = 100, plg_fundID = 1, plg_depID = 100 WHERE plg_GroupKey = 'needs-repair'");
    $connection->exec("UPDATE pledge_denominations_pdem SET plg_depID = 100 WHERE pdem_plg_GroupKey = 'needs-repair'");
    $expected = $snapshot();
    foreach ($expected['pledge_plg'] as &$row) {
        if ($row['plg_GroupKey'] === 'anonymous') {
            $row['plg_FamID'] = null;
        } elseif ($row['plg_GroupKey'] === 'undeposited') {
            $row['plg_depID'] = null;
        }
    }
    unset($row);
    $upgrade();
    Assert::same($fresh, $constraints());
    Assert::same($expected, $snapshot(), 'Amounts, attribution, deposit balances, historical IDs and receipt/audit snapshots survive');
    $assertEnforced();
    $connection->exec('ALTER TABLE pledge_denominations_pdem DROP FOREIGN KEY fk_pdem_deposit');
    $upgrade();
    $upgrade();
    Assert::same($fresh, $constraints());
    Assert::same($expected, $snapshot());
    $reject(fn () => $connection->exec('DELETE FROM deposit_dep WHERE dep_ID = 101'), 1451);
} finally {
    $connection = $propel = null;
    $admin->exec("DROP DATABASE `$schema`");
    ini_set('error_log', $previousLog);
    unlink($log);
}
