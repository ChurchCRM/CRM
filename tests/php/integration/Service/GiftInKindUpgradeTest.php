<?php

declare(strict_types=1);

use ChurchCRM\Utils\SQLUtils;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

$steps = json_decode((string) file_get_contents(APP_ROOT . '/mysql/upgrade.json'), true, 512, JSON_THROW_ON_ERROR);
Assert::contains('/mysql/upgrade/7.10.0-gift-in-kind.sql', $steps['current']['scripts']);
Assert::same('7.10.0', $steps['current']['dbVersion']);

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'gift_in_kind_test_' . bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

try {
    $connection = new PDO($dsn . ';dbname=' . $schema . ';charset=utf8mb4', $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    // A 7.9.x database: the 7.8.8 install with the bank transfer method.
    SQLUtils::sqlImport(dirname(__DIR__) . '/fixtures/Install-7.8.8.sql', $connection);
    foreach (['7.9.1-bank-transfer.sql', '7.9.2-bank-transfer.sql'] as $script) {
        SQLUtils::sqlImport(APP_ROOT . '/mysql/upgrade/' . $script, $connection);
    }
    $upgrade = static fn () => SQLUtils::sqlImport(APP_ROOT . '/mysql/upgrade/7.10.0-gift-in-kind.sql', $connection);
    $readRows = static fn (): array => $connection->query('SELECT * FROM pledge_plg ORDER BY plg_plgID')->fetchAll(PDO::FETCH_ASSOC);
    $readMethod = static fn (): array => $connection->query(
        "SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pledge_plg' AND COLUMN_NAME = 'plg_method'"
    )->fetch(PDO::FETCH_ASSOC);
    $readTable = static fn (): string => (string) $connection->query('SHOW CREATE TABLE pledge_plg')->fetchColumn(1);

    $connection->exec(
        "INSERT INTO pledge_plg (plg_FamID, plg_FYID, plg_date, plg_amount, plg_method, plg_PledgeOrPayment, plg_fundID, plg_CheckNo, plg_comment, plg_NonDeductible, plg_GroupKey, plg_TransferReference)
         VALUES (1, 29, '2026-03-01', 125.50, 'CHECK', 'Payment', 1, 4021, 'Easter offering', 0, 'cash-check-4021', NULL),
                (1, 29, '2026-03-02', 60.00, 'TRANSFER', 'Payment', 1, NULL, NULL, 0, 'transfer-0302', 'ETR-1'),
                (2, 29, '2026-03-08', 40.00, NULL, 'Payment', 1, NULL, NULL, 0, 'cash-0308', NULL)"
    );
    $before = $readRows();

    $upgrade();

    $method = $readMethod();
    Assert::same("enum('CREDITCARD','CHECK','CASH','BANKDRAFT','TRANSFER','NONCASH')", $method['COLUMN_TYPE'], 'offers gift in kind as a method');
    Assert::same('YES', $method['IS_NULLABLE'], 'the method stays optional');
    Assert::contains("enum('CREDITCARD','CHECK','CASH','BANKDRAFT','TRANSFER','NONCASH') default NULL", (string) file_get_contents(APP_ROOT . '/mysql/install/Install.sql'), 'a new install gets the same column');
    Assert::same($before, $readRows(), 'keeps every existing payment unchanged');

    $connection->exec(
        "INSERT INTO pledge_plg (plg_FamID, plg_FYID, plg_date, plg_amount, plg_method, plg_PledgeOrPayment, plg_fundID, plg_comment, plg_NonDeductible, plg_GroupKey)
         VALUES (2, 29, '2026-03-15', 300.00, 'NONCASH', 'Payment', 1, 'Upright piano', 0, 'inkind-0315')"
    );
    Assert::same('NONCASH', $connection->query("SELECT plg_method FROM pledge_plg WHERE plg_GroupKey = 'inkind-0315'")->fetchColumn(), 'records a gift in kind');

    $table = $readTable();
    $rows = $readRows();
    $upgrade();
    Assert::same($table, $readTable(), 'a second run leaves the table definition as it is');
    Assert::same($rows, $readRows(), 'a second run keeps every row, the gift in kind included');
} finally {
    $connection = null;
    $admin->exec("DROP DATABASE `$schema`");
}
