<?php

declare(strict_types=1);

use ChurchCRM\Service\FundRaiserService;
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
$schemas = ['legacy' => 'paddle_unique_legacy_' . $suffix, 'install' => 'paddle_unique_install_' . $suffix];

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
        $connection->exec("INSERT INTO person_per (per_ID, per_FirstName, per_DateEntered) VALUES
            (21, 'First', NOW()), (22, 'Second', NOW()), (23, 'Third', NOW()), (24, 'Fourth', NOW()), (25, 'Fifth', NOW())");
        $connection->exec("INSERT INTO fundraiser_fr (fr_ID, fr_title, fr_EnteredDate) VALUES (10, 'Auction', '2026-01-01'), (11, 'Raffle', '2026-01-01')");
        $connection->exec("INSERT INTO donateditem_di (di_ID, di_item, di_FR_ID, di_title, di_donor_ID, di_buyer_ID, di_EnteredDate, di_sellprice)
            VALUES (30, 'A1', 10, 'Quilt', 21, 22, '2026-01-01', 80)");
        $connection->exec('INSERT INTO multibuy_mb (mb_ID, mb_per_ID, mb_item_ID, mb_count) VALUES (50, 24, 30, 3)');
    }
    $legacy->exec('INSERT INTO paddlenum_pn (pn_ID, pn_fr_ID, pn_Num, pn_per_ID) VALUES
        (40, 10, 1, 21), (41, 10, 1, 22), (42, 10, 2, 23), (43, 10, 2, 0), (44, 10, 1, 24), (45, 10, 5, 25),
        (46, 11, 1, 21), (47, 11, 1, 22), (48, 10, NULL, 0), (49, 10, NULL, 0)');

    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $schemas['legacy'], 'user' => $user, 'password' => $password]);
    $container = Propel::getServiceContainer();
    $container->setAdapterClass('default', 'mysql');
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    $log = new TestHandler();
    $logger = new Logger('test', [$log]);
    (new ReflectionProperty(LoggerUtils::class, 'appLogger'))->setValue(null, $logger);
    // A second session sees only committed rows, so it shows whether a warning is written before or after commit.
    $observer = new PDO($dsn . ';dbname=' . $schemas['legacy'], $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $numberAtWarning = $observer->prepare('SELECT pn_Num FROM paddlenum_pn WHERE pn_ID = ?');
    $committedAtWarning = [];
    $logger->pushProcessor(static function ($record) use ($numberAtWarning, &$committedAtWarning) {
        if (str_contains($record->message, 'now holds a new one')) {
            $numberAtWarning->execute([$record->context['paddleId']]);
            $committedAtWarning[] = (int) $numberAtWarning->fetchColumn() === (int) $record->context['newNumber'];
        }

        return $record;
    });
    $upgrade = static function (): void {
        require APP_ROOT . '/mysql/upgrade/7.9.1-paddle-number-unique.php';
    };
    $renumbered = static fn (): array => array_values(array_map(
        static fn ($record): array => $record->context,
        array_filter($log->getRecords(), static fn ($record): bool => str_contains($record->message, 'now holds a new one')),
    ));
    $snapshot = static fn (PDO $connection): array => [
        $connection->query('SELECT pn_ID, pn_fr_ID, pn_Num, pn_per_ID FROM paddlenum_pn ORDER BY pn_ID')->fetchAll(PDO::FETCH_NUM),
        $connection->query('SELECT di_ID, di_buyer_ID, di_sellprice FROM donateditem_di ORDER BY di_ID')->fetchAll(PDO::FETCH_NUM),
        $connection->query('SELECT mb_ID, mb_per_ID, mb_count FROM multibuy_mb ORDER BY mb_ID')->fetchAll(PDO::FETCH_NUM),
    ];
    $uniqueKey = static fn (PDO $connection): array => $connection->query(
        "SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'paddlenum_pn' AND INDEX_NAME = 'paddlenum_pn_fr_num_uidx'
         ORDER BY SEQ_IN_INDEX"
    )->fetchAll(PDO::FETCH_NUM);

    // The 7.9.1 block runs the foreign keys first; they turn the unassigned 0 into NULL.
    require APP_ROOT . '/mysql/upgrade/7.9.1-fundraiser-foreign-keys.php';
    $before = $snapshot($legacy);
    $upgrade();

    // The first saved holder keeps each number; later holders get the next free number in their fundraiser.
    Assert::same([
        ['40', '10', '1', '21'], ['41', '10', '6', '22'], ['42', '10', '2', '23'], ['43', '10', '7', null],
        ['44', '10', '8', '24'], ['45', '10', '5', '25'], ['46', '11', '1', '21'], ['47', '11', '2', '22'],
        ['48', '10', null, null], ['49', '10', null, null],
    ], array_map(static fn (array $row): array => array_map(static fn ($value): ?string => $value === null ? null : (string) $value, $row), $snapshot($legacy)[0]));
    Assert::same(array_slice($before, 1), array_slice($snapshot($legacy), 1));
    Assert::same([
        ['paddleId' => 41, 'fundraiserId' => 10, 'oldNumber' => 1, 'personId' => 22, 'newNumber' => 6],
        ['paddleId' => 43, 'fundraiserId' => 10, 'oldNumber' => 2, 'personId' => null, 'newNumber' => 7],
        ['paddleId' => 44, 'fundraiserId' => 10, 'oldNumber' => 1, 'personId' => 24, 'newNumber' => 8],
        ['paddleId' => 47, 'fundraiserId' => 11, 'oldNumber' => 1, 'personId' => 22, 'newNumber' => 2],
    ], array_map(
        static fn (array $context): array => array_map(static fn ($value): ?int => $value === null ? null : (int) $value, $context),
        $renumbered(),
    ));
    Assert::same([true, true, true, true], $committedAtWarning);
    Assert::same($uniqueKey($db['install']), $uniqueKey($legacy));
    Assert::same([['paddlenum_pn_fr_num_uidx', 0, 1, 'pn_fr_ID'], ['paddlenum_pn_fr_num_uidx', 0, 2, 'pn_Num']], array_map(
        static fn (array $row): array => [$row[0], (int) $row[1], (int) $row[2], $row[3]],
        $uniqueKey($legacy),
    ));

    // A second run, and a run interrupted after the renumbering, change nothing more.
    $after = $snapshot($legacy);
    $upgrade();
    Assert::same($after, $snapshot($legacy));
    $legacy->exec('ALTER TABLE paddlenum_pn DROP INDEX paddlenum_pn_fr_num_uidx');
    $upgrade();
    Assert::same($after, $snapshot($legacy));
    Assert::same($uniqueKey($db['install']), $uniqueKey($legacy));
    Assert::same(4, count($renumbered()));

    foreach ($db as $connection) {
        $connection->exec('INSERT INTO paddlenum_pn (pn_fr_ID, pn_Num, pn_per_ID) VALUES (10, 90, 21), (11, 90, 21), (10, NULL, 22), (10, NULL, 23)');
        $error = Assert::exception(
            static fn () => $connection->exec('INSERT INTO paddlenum_pn (pn_fr_ID, pn_Num, pn_per_ID) VALUES (10, 90, 22)'),
            PDOException::class,
        );
        Assert::same(1062, (int) $error->errorInfo[1]);
        Assert::true(FundRaiserService::isPaddleNumberConflict(new RuntimeException('Unable to execute INSERT statement', 0, $error)));
    }
    Assert::false(FundRaiserService::isPaddleNumberConflict(Assert::exception(
        static fn () => $legacy->exec('INSERT INTO paddlenum_pn (pn_fr_ID, pn_Num, pn_per_ID) VALUES (99, 1, 21)'),
        PDOException::class,
    )));

    // Above the highest number there is no room left, so later holders take the lowest unused numbers.
    $legacy->exec('ALTER TABLE paddlenum_pn DROP INDEX paddlenum_pn_fr_num_uidx');
    $legacy->exec("INSERT INTO fundraiser_fr (fr_ID, fr_title, fr_EnteredDate) VALUES (12, 'Full top', '2026-01-01'), (13, 'Near top', '2026-01-01')");
    $legacy->exec('INSERT INTO paddlenum_pn (pn_ID, pn_fr_ID, pn_Num, pn_per_ID) VALUES
        (60, 12, 1, 21), (61, 12, 1, 22), (62, 12, 16777215, 23),
        (70, 13, 1, 21), (71, 13, 1, 22), (72, 13, 1, 23), (73, 13, 2, 24), (74, 13, 16777214, 25)');
    $overflowRows = static fn (): array => $legacy->query('SELECT pn_ID, pn_Num FROM paddlenum_pn WHERE pn_fr_ID IN (12, 13) ORDER BY pn_ID')->fetchAll(PDO::FETCH_NUM);

    // A failed renumbering rolls back every change and logs none.
    $legacy->exec("CREATE TRIGGER paddle_renumber_refused BEFORE UPDATE ON paddlenum_pn FOR EACH ROW
        BEGIN IF NEW.pn_ID = 72 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'renumber refused'; END IF; END");
    $beforeOverflow = $overflowRows();
    $warningsBefore = count($renumbered());
    Assert::exception($upgrade, Exception::class, '%a% renumber refused');
    Assert::same($beforeOverflow, $overflowRows());
    Assert::same($warningsBefore, count($renumbered()));
    Assert::same([], $uniqueKey($legacy));
    $legacy->exec('DROP TRIGGER paddle_renumber_refused');

    $upgrade();
    Assert::same([
        [60, 1], [61, 2], [62, 16777215], [70, 1], [71, 16777215], [72, 3], [73, 2], [74, 16777214],
    ], array_map(static fn (array $row): array => array_map('intval', $row), $overflowRows()));
    Assert::same([[61, 2], [71, 16777215], [72, 3]], array_map(
        static fn (array $context): array => [(int) $context['paddleId'], (int) $context['newNumber']],
        array_slice($renumbered(), $warningsBefore),
    ));
    Assert::same(array_fill(0, 7, true), $committedAtWarning);
    Assert::same($uniqueKey($db['install']), $uniqueKey($legacy));
} finally {
    foreach ($schemas as $schema) {
        $admin->exec("DROP DATABASE IF EXISTS `$schema`");
    }
}
