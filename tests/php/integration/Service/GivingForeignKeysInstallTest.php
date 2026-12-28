<?php

declare(strict_types=1);

use ChurchCRM\Utils\SQLUtils;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'giving_fk_install_test_' . bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

try {
    $connection = new PDO($dsn . ';dbname=' . $schema . ';charset=utf8mb4', $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $connection);

    $constraints = static fn (): array => $connection->query("SELECT r.CONSTRAINT_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE,
        c.COLUMN_TYPE, c.IS_NULLABLE FROM information_schema.REFERENTIAL_CONSTRAINTS r
        JOIN information_schema.KEY_COLUMN_USAGE k USING (CONSTRAINT_SCHEMA, TABLE_NAME, CONSTRAINT_NAME)
        JOIN information_schema.COLUMNS c ON c.TABLE_SCHEMA = k.TABLE_SCHEMA AND c.TABLE_NAME = k.TABLE_NAME AND c.COLUMN_NAME = k.COLUMN_NAME
        WHERE r.CONSTRAINT_SCHEMA = DATABASE() AND r.TABLE_NAME IN ('pledge_plg', 'pledge_denominations_pdem') ORDER BY r.CONSTRAINT_NAME")->fetchAll(PDO::FETCH_ASSOC);
    $fresh = $constraints();
    Assert::count(5, $fresh);
    Assert::same(
        ['fk_pdem_deposit', 'fk_plg_deposit', 'fk_plg_donor', 'fk_plg_family', 'fk_plg_fund'],
        array_column($fresh, 'CONSTRAINT_NAME'),
        'A fresh install carries all five giving foreign keys'
    );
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
} finally {
    $connection = null;
    $admin->exec("DROP DATABASE `$schema`");
}
