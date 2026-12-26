<?php

declare(strict_types=1);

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
$schemas = ['legacy' => 'fundraiser_keys_legacy_' . $suffix, 'install' => 'fundraiser_keys_install_' . $suffix];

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
        $connection->exec("INSERT INTO person_per (per_ID, per_FirstName, per_DateEntered) VALUES (20, 'Donor', NOW()), (21, 'Buyer', NOW())");
        $connection->exec("INSERT INTO fundraiser_fr (fr_ID, fr_title, fr_EnteredDate, fr_fund_ID) VALUES (10, 'Auction', '2026-01-01', 1), (11, 'Empty', '2026-01-01', NULL)");
        $connection->exec("INSERT INTO donateditem_di (di_ID, di_item, di_FR_ID, di_title, di_donor_ID, di_buyer_ID, di_EnteredDate, di_sellprice)
            VALUES (30, 'A1', 10, 'Quilt', 20, 21, '2026-01-01', 80)");
        $connection->exec('INSERT INTO paddlenum_pn (pn_ID, pn_fr_ID, pn_Num, pn_per_ID) VALUES (40, 10, 1, 21)');
        $connection->exec('INSERT INTO multibuy_mb (mb_ID, mb_per_ID, mb_item_ID, mb_count) VALUES (50, 21, 30, 3)');
    }
    $legacy->exec("INSERT INTO donateditem_di (di_ID, di_item, di_FR_ID, di_title, di_donor_ID, di_buyer_ID, di_EnteredDate, di_sellprice)
        VALUES (31, 'A2', 10, 'Unsold', 0, 0, '2026-01-01', 0),
               (32, 'A3', 10, 'Historical', 99, 98, '2026-01-01', 25)");
    $legacy->exec('INSERT INTO paddlenum_pn (pn_ID, pn_fr_ID, pn_Num, pn_per_ID) VALUES (41, 10, 2, 0)');
    $legacy->exec('UPDATE fundraiser_fr SET fr_fund_ID = 0 WHERE fr_ID = 11');
    $legacy->exec('INSERT INTO multibuy_mb (mb_ID, mb_per_ID, mb_item_ID, mb_count) VALUES (51, 98, 99, 2)');

    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $schemas['legacy'], 'user' => $user, 'password' => $password]);
    $container = Propel::getServiceContainer();
    $container->setAdapterClass('default', 'mysql');
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    $log = new TestHandler();
    (new ReflectionProperty(LoggerUtils::class, 'appLogger'))->setValue(null, new Logger('test', [$log]));
    $upgrade = static function (): void {
        require APP_ROOT . '/mysql/upgrade/7.9.1-fundraiser-foreign-keys.php';
    };

    $snapshot = static fn (PDO $connection): array => [
        $connection->query('SELECT * FROM fundraiser_fr ORDER BY fr_ID')->fetchAll(PDO::FETCH_ASSOC),
        $connection->query('SELECT * FROM donateditem_di ORDER BY di_ID')->fetchAll(PDO::FETCH_ASSOC),
        $connection->query('SELECT * FROM paddlenum_pn ORDER BY pn_ID')->fetchAll(PDO::FETCH_ASSOC),
        $connection->query('SELECT * FROM multibuy_mb ORDER BY mb_ID')->fetchAll(PDO::FETCH_ASSOC),
    ];
    $before = $snapshot($legacy);
    Assert::exception($upgrade, RuntimeException::class, '%a%unresolved references%a%');
    Assert::same($before, $snapshot($legacy));
    $audits = [];
    $errors = [];
    foreach ($log->getRecords() as $record) {
        if (str_contains($record->message, 'reference audit')) {
            $audits[$record->context['column']] = [$record->context['zeroCount'], $record->context['danglingCount']];
        } elseif (str_contains($record->message, 'restore the missing parent')) {
            $errors[] = $record->context;
        }
    }
    Assert::same([
        'fr_fund_ID' => [1, 0], 'di_FR_ID' => [0, 0], 'di_donor_ID' => [1, 1], 'di_buyer_ID' => [1, 1],
        'pn_fr_ID' => [0, 0], 'pn_per_ID' => [1, 0], 'mb_per_ID' => [0, 1], 'mb_item_ID' => [0, 1],
    ], $audits);
    Assert::same(4, count($errors));

    // A verified administrator repair restores the references without discarding sales.
    $legacy->exec('UPDATE donateditem_di SET di_donor_ID = 20, di_buyer_ID = 21 WHERE di_ID = 32');
    $legacy->exec('UPDATE multibuy_mb SET mb_per_ID = 21, mb_item_ID = 32 WHERE mb_ID = 51');
    $upgrade();
    Assert::same([null, null], $legacy->query('SELECT di_donor_ID, di_buyer_ID FROM donateditem_di WHERE di_ID = 31')->fetch(PDO::FETCH_NUM));
    Assert::null($legacy->query('SELECT pn_per_ID FROM paddlenum_pn WHERE pn_ID = 41')->fetchColumn());
    Assert::null($legacy->query('SELECT fr_fund_ID FROM fundraiser_fr WHERE fr_ID = 11')->fetchColumn());
    Assert::same(105.0, (float) $legacy->query('SELECT SUM(di_sellprice) FROM donateditem_di')->fetchColumn());
    Assert::same(5, (int) $legacy->query('SELECT SUM(mb_count) FROM multibuy_mb')->fetchColumn());
    $after = $snapshot($legacy);
    $legacy->exec('ALTER TABLE donateditem_di DROP FOREIGN KEY fk_di_donor, DROP INDEX donateditem_di_di_donor_ID_idx');
    $upgrade();
    Assert::same($after, $snapshot($legacy));
    $upgrade();
    Assert::same($after, $snapshot($legacy));

    $constraints = static fn (PDO $connection): array => $connection->query(
        "SELECT k.TABLE_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE
         FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r
         ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
         WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME IN ('fundraiser_fr', 'donateditem_di', 'paddlenum_pn', 'multibuy_mb')
         ORDER BY k.TABLE_NAME, k.COLUMN_NAME"
    )->fetchAll(PDO::FETCH_NUM);
    Assert::same(8, count($constraints($legacy)));
    Assert::same($constraints($db['install']), $constraints($legacy));

    $reject = static function (PDO $connection, string $sql, int $code): void {
        $error = Assert::exception(static fn (): int|false => $connection->exec($sql), PDOException::class);
        Assert::same($code, (int) $error->errorInfo[1], $sql);
    };
    foreach ($db as $connection) {
        foreach ([
            'UPDATE fundraiser_fr SET fr_fund_ID = 99 WHERE fr_ID = 10',
            'UPDATE donateditem_di SET di_FR_ID = 99 WHERE di_ID = 30',
            'UPDATE donateditem_di SET di_donor_ID = 99 WHERE di_ID = 30',
            'UPDATE donateditem_di SET di_buyer_ID = 99 WHERE di_ID = 30',
            'UPDATE paddlenum_pn SET pn_fr_ID = 99 WHERE pn_ID = 40',
            'UPDATE paddlenum_pn SET pn_per_ID = 99 WHERE pn_ID = 40',
            'UPDATE multibuy_mb SET mb_per_ID = 99 WHERE mb_ID = 50',
            'UPDATE multibuy_mb SET mb_item_ID = 99 WHERE mb_ID = 50',
            "INSERT INTO fundraiser_fr (fr_title, fr_EnteredDate, fr_fund_ID) VALUES ('Orphan', '2026-01-01', 99)",
            "INSERT INTO donateditem_di (di_item, di_FR_ID, di_title, di_EnteredDate) VALUES ('X1', 99, 'Orphan', '2026-01-01')",
            "INSERT INTO donateditem_di (di_item, di_FR_ID, di_title, di_donor_ID, di_EnteredDate) VALUES ('X1', 10, 'Orphan', 99, '2026-01-01')",
            "INSERT INTO donateditem_di (di_item, di_FR_ID, di_title, di_buyer_ID, di_EnteredDate) VALUES ('X1', 10, 'Orphan', 99, '2026-01-01')",
            'INSERT INTO paddlenum_pn (pn_fr_ID, pn_Num, pn_per_ID) VALUES (99, 9, 21)',
            'INSERT INTO paddlenum_pn (pn_fr_ID, pn_Num, pn_per_ID) VALUES (10, 9, 99)',
            'INSERT INTO multibuy_mb (mb_per_ID, mb_item_ID, mb_count) VALUES (21, 99, 1)',
            'INSERT INTO multibuy_mb (mb_per_ID, mb_item_ID, mb_count) VALUES (99, 30, 1)',
        ] as $sql) {
            $reject($connection, $sql, 1452);
        }
        foreach ([
            'DELETE FROM donationfund_fun WHERE fun_ID = 1',
            'DELETE FROM fundraiser_fr WHERE fr_ID = 10',
            'DELETE FROM person_per WHERE per_ID = 20',
            'DELETE FROM person_per WHERE per_ID = 21',
            'DELETE FROM donateditem_di WHERE di_ID = 30',
        ] as $sql) {
            $reject($connection, $sql, 1451);
        }
        Assert::same(1, $connection->exec('DELETE FROM fundraiser_fr WHERE fr_ID = 11'));
    }
} finally {
    foreach ($schemas as $schema) {
        $admin->exec("DROP DATABASE IF EXISTS `$schema`");
    }
}
