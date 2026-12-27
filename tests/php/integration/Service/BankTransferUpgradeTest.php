<?php

declare(strict_types=1);

use ChurchCRM\Utils\SQLUtils;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

$steps = json_decode((string) file_get_contents(APP_ROOT . '/mysql/upgrade.json'), true, 512, JSON_THROW_ON_ERROR);
$scriptsFor = static function (string $dbVersion) use ($steps): array {
    foreach ($steps as $step) {
        if (($step['dbVersion'] ?? '') === $dbVersion) {
            return $step['scripts'];
        }
    }

    return [];
};
Assert::contains('/mysql/upgrade/7.9.1-bank-transfer.sql', $scriptsFor('7.9.1'));
Assert::contains('/mysql/upgrade/7.9.2-bank-transfer.sql', $scriptsFor('7.9.2'));

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

// The 7.8.8 install has the payment method enum and no transfer reference, the state a database
// that reached 7.9.1 from the release package is in.
$paths = [
    'A database already at 7.9.1' => ['7.9.2-bank-transfer.sql'],
    'A database upgrading from 7.9.0' => ['7.9.1-bank-transfer.sql', '7.9.2-bank-transfer.sql'],
];

foreach ($paths as $scenario => $scripts) {
    $schema = 'bank_transfer_test_' . bin2hex(random_bytes(6));
    $admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    try {
        $connection = new PDO($dsn . ';dbname=' . $schema . ';charset=utf8mb4', $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        SQLUtils::sqlImport(dirname(__DIR__) . '/fixtures/Install-7.8.8.sql', $connection);
        $upgrade = static function () use ($scripts, $connection): void {
            foreach ($scripts as $script) {
                SQLUtils::sqlImport(APP_ROOT . '/mysql/upgrade/' . $script, $connection);
            }
        };
        $readRows = static fn (): array => $connection->query('SELECT * FROM pledge_plg ORDER BY plg_plgID')->fetchAll(PDO::FETCH_ASSOC);
        $readColumn = static fn (string $name): array|false => $connection->query(
            "SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, ORDINAL_POSITION FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pledge_plg' AND COLUMN_NAME = " . $connection->quote($name)
        )->fetch(PDO::FETCH_ASSOC);
        $readTable = static fn (): string => (string) $connection->query('SHOW CREATE TABLE pledge_plg')->fetchColumn(1);

        Assert::false($readColumn('plg_TransferReference'), "$scenario: starts without the transfer reference");
        $connection->exec(
            "INSERT INTO pledge_plg (plg_FamID, plg_FYID, plg_date, plg_amount, plg_method, plg_PledgeOrPayment, plg_fundID, plg_CheckNo, plg_comment, plg_NonDeductible, plg_GroupKey)
             VALUES (1, 29, '2026-03-01', 125.50, 'CHECK', 'Payment', 1, 4021, 'Easter offering', 0, 'cash-check-4021'),
                    (1, 29, '2026-01-01', 1200.00, 'BANKDRAFT', 'Pledge', 1, NULL, NULL, 0, 'pledge-2026'),
                    (2, 29, '2026-03-08', 40.00, 'CASH', 'Payment', 1, NULL, NULL, 5.00, 'cash-0308')"
        );
        $before = $readRows();

        $upgrade();

        Assert::same("enum('CREDITCARD','CHECK','CASH','BANKDRAFT','TRANSFER')", $readColumn('plg_method')['COLUMN_TYPE'], "$scenario: offers bank transfer as a method");
        $reference = $readColumn('plg_TransferReference');
        Assert::same('varchar(255)', $reference['COLUMN_TYPE'], "$scenario: adds the transfer reference");
        Assert::same('YES', $reference['IS_NULLABLE'], "$scenario: the reference is optional");
        Assert::same((int) $readColumn('plg_CheckNo')['ORDINAL_POSITION'] + 1, (int) $reference['ORDINAL_POSITION'], "$scenario: the reference follows the check number");
        $after = $readRows();
        Assert::same(array_fill(0, count($before), null), array_column($after, 'plg_TransferReference'), "$scenario: existing rows have no reference");
        Assert::same($before, array_map(static function (array $row): array {
            unset($row['plg_TransferReference']);

            return $row;
        }, $after), "$scenario: keeps every existing pledge and payment unchanged");

        $connection->exec(
            "INSERT INTO pledge_plg (plg_FamID, plg_FYID, plg_date, plg_amount, plg_method, plg_PledgeOrPayment, plg_fundID, plg_TransferReference, plg_NonDeductible, plg_GroupKey)
             VALUES (2, 29, '2026-03-15', 60.00, 'TRANSFER', 'Payment', 1, 'ETR-2026-0315', 0, 'transfer-0315')"
        );
        Assert::same(['TRANSFER', 'ETR-2026-0315'], array_values($connection->query(
            "SELECT plg_method, plg_TransferReference FROM pledge_plg WHERE plg_GroupKey = 'transfer-0315'"
        )->fetch(PDO::FETCH_ASSOC)), "$scenario: records a bank transfer with its reference");

        $table = $readTable();
        $rows = $readRows();
        $upgrade();
        Assert::same($table, $readTable(), "$scenario: a second run leaves the table definition as it is");
        Assert::same($rows, $readRows(), "$scenario: a second run keeps every row, the bank transfer included");
    } finally {
        $connection = null;
        $admin->exec("DROP DATABASE `$schema`");
    }
}
