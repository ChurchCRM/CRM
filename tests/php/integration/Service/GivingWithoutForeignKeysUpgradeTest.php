<?php

declare(strict_types=1);

use ChurchCRM\dto\PledgeGroupInput;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\DepositQuery;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\Service\PledgeWriter;
use ChurchCRM\Service\UpgradeService;
use ChurchCRM\Utils\SQLUtils;
use ChurchCRM\Utils\VersionUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

// Only new installs carry the giving foreign keys (#13881). An existing church with
// dangling giving references still upgrades, keeps every row, and can still work with them.

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'giving_legacy_upgrade_' . bin2hex(random_bytes(6));

try {
    $admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $db = new PDO($dsn . ';dbname=' . $schema, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport(dirname(__DIR__) . '/fixtures/Install-7.8.8.sql', $db);
    $db->exec('DELETE FROM version_ver');
    $db->exec("INSERT INTO version_ver (ver_version) VALUES ('7.8.8')");
    $db->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered) VALUES (10, 'Smith', NOW())");
    $db->exec("INSERT INTO deposit_dep (dep_ID, dep_Date, dep_Comment, dep_EnteredBy, dep_Closed, dep_Type) VALUES (5, '2024-05-05', 'Open', 1, 0, 'Bank')");
    $db->exec("INSERT INTO pledge_plg (plg_plgID, plg_FamID, plg_FYID, plg_date, plg_amount, plg_method, plg_PledgeOrPayment, plg_fundID, plg_depID, plg_NonDeductible, plg_GroupKey) VALUES
        (1, 10, 28, '2024-05-05', 10, 'CASH', 'Payment', 1, 5, 0, 'clean'),
        (2, 10, 28, '2024-05-05', 20, 'CASH', 'Payment', 1, 99, 0, 'gone-deposit'),
        (3, 98, 28, '2024-05-05', 40, 'CASH', 'Payment', 1, 5, 0, 'gone-family'),
        (4, 10, 28, '2024-05-05', 80, 'CASH', 'Payment', 97, 0, 0, 'gone-fund'),
        (5, 10, 28, '2024-05-05', 160, 'CASH', 'Pledge', 1, 0, 0, 'zero-deposit')");
    $db->exec("INSERT INTO pledge_denominations_pdem (pdem_plg_GroupKey, plg_depID, pdem_denominationID, pdem_denominationQuantity) VALUES ('clean', 5, 1, 2), ('gone-deposit', 99, 1, 3)");
    $rows = static fn (): array => $db->query('SELECT plg_plgID, plg_FamID, plg_fundID, plg_depID, plg_amount FROM pledge_plg ORDER BY plg_plgID')->fetchAll(PDO::FETCH_NUM);
    $before = $rows();

    $container = Propel::getServiceContainer();
    $container->closeConnections();
    $container->setAdapterClass('default', 'mysql');
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $schema, 'user' => $user, 'password' => $password]);
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    Propel::disableInstancePooling();
    require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';
    SystemURLs::init('', [], APP_ROOT);
    SystemConfig::init();
    $_SESSION = [];

    Assert::true(UpgradeService::upgradeDatabaseVersion(), 'dangling giving data does not stop the upgrade');
    Assert::same(VersionUtils::getInstalledVersion(), $db->query('SELECT ver_version FROM version_ver ORDER BY ver_ID DESC LIMIT 1')->fetchColumn());
    Assert::same($before, $rows(), 'the upgrade rewrites no gift');
    Assert::same(0, (int) $db->query("SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()
        AND TABLE_NAME IN ('pledge_plg', 'pledge_denominations_pdem')")->fetchColumn(), 'an upgrade adds no giving foreign keys');

    $payment = static fn (?int $depositId, float $amount): PledgeGroupInput => new PledgeGroupInput(
        type: Pledge::TYPE_PAYMENT,
        familyId: 10,
        date: '2024-05-05',
        funds: [['fundId' => 1, 'amount' => $amount, 'nonDeductible' => 0.0, 'comment' => '']],
        method: 'CASH',
        depositId: $depositId,
    );
    $amount = static fn (int $id): float => (float) $db->query("SELECT plg_amount FROM pledge_plg WHERE plg_plgID = $id")->fetchColumn();
    $writer = new PledgeWriter(1);

    // A payment left on a deleted deposit can be corrected in place, then moved to a real deposit.
    $writer->replace('gone-deposit', $payment(99, 21.0));
    Assert::same(21.0, $amount(2));
    $writer->replace('gone-deposit', $payment(5, 22.0));
    Assert::same(22.0, $amount(2));
    Assert::same(5, (int) $db->query('SELECT plg_depID FROM pledge_plg WHERE plg_plgID = 2')->fetchColumn());

    // No write adds a new dangling reference.
    Assert::exception(static fn () => $writer->create($payment(99, 5.0)), UnexpectedValueException::class, 'Deposit not found');
    Assert::exception(static fn () => $writer->replace('clean', $payment(99, 5.0)), UnexpectedValueException::class, 'Deposit not found');
    Assert::same(10.0, $amount(1));

    // A payment whose fund or family is gone can still be deleted.
    $writer->delete('gone-fund');

    DepositQuery::create()->findPk(5)->delete();
    Assert::same([5], array_map(intval(...), $db->query('SELECT plg_plgID FROM pledge_plg ORDER BY plg_plgID')->fetchAll(PDO::FETCH_COLUMN)));
    Assert::same(['99'], array_map(strval(...), $db->query('SELECT plg_depID FROM pledge_denominations_pdem')->fetchAll(PDO::FETCH_COLUMN)), 'only the deleted deposit loses its cash counts');
} finally {
    Propel::getServiceContainer()->closeConnections();
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
