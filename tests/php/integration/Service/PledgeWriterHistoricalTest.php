<?php

declare(strict_types=1);

use ChurchCRM\dto\PledgeGroupInput;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\Service\PledgeWriter;
use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'pledge_writer_historical_test_' . bin2hex(random_bytes(6));

try {
    $admin->exec("CREATE DATABASE `$schema`");
    $db = new PDO($dsn . ';dbname=' . $schema, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $db);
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

    $db->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered) VALUES (10, 'Smith', NOW())");
    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_fam_ID, per_DateEntered) VALUES (20, 'Member', 10, NOW())");
    $db->exec("INSERT INTO deposit_dep (dep_ID, dep_Date, dep_Comment, dep_EnteredBy, dep_Closed, dep_Type) VALUES (5, '2024-05-05', 'Closed', 1, 1, 'Bank')");

    $payment = static fn (): PledgeGroupInput => new PledgeGroupInput(
        type: Pledge::TYPE_PAYMENT,
        familyId: 10,
        date: '2024-05-05',
        funds: [['fundId' => 1, 'amount' => 25.0, 'nonDeductible' => 0.0, 'comment' => '']],
        method: 'CASH',
        depositId: 5,
        personId: 20,
    );
    $count = static fn (): int => (int) $db->query('SELECT COUNT(*) FROM pledge_plg WHERE plg_depID = 5')->fetchColumn();
    $writer = new PledgeWriter(1);

    // An office payment cannot be added to a closed deposit.
    Assert::exception(static fn () => $writer->create($payment()), DomainException::class, 'Cannot add a payment to a closed deposit');
    Assert::same(0, $count());

    // An imported (historical) payment is exempt from the closed-deposit guard.
    $writer->create($payment(), true);
    Assert::same(1, $count());

    // A batch writes each gift under its own key, after the keys already used.
    Assert::same(2, $writer->createHistorical([$payment(), $payment()]));
    Assert::same(
        ['cash|0|10|1|2024-05-05', 'cash|1|10|1|2024-05-05', 'cash|2|10|1|2024-05-05'],
        $db->query('SELECT plg_GroupKey FROM pledge_plg ORDER BY plg_GroupKey')->fetchAll(PDO::FETCH_COLUMN),
    );
    Assert::same(3, (int) $db->query("SELECT COUNT(*) FROM finance_audit_faud WHERE faud_EntityType = 'pledge_group'")->fetchColumn());
    Assert::same(3, (int) $db->query('SELECT COUNT(*) FROM pledge_plg WHERE plg_FamID = 10 AND plg_PerID IS NULL')->fetchColumn());

    // A check number that differs only in case is the same key to the database.
    $check = static fn (string $number): PledgeGroupInput => new PledgeGroupInput(
        type: Pledge::TYPE_PAYMENT,
        familyId: 10,
        date: '2024-05-12',
        funds: [['fundId' => 1, 'amount' => 25.0, 'nonDeductible' => 0.0, 'comment' => '']],
        method: 'CHECK',
        checkNo: $number,
    );
    Assert::same('A1|0|10|1|2024-05-12', $writer->create($check('A1'), true));
    Assert::same('a1|1|10|1|2024-05-12', $writer->create($check('a1'), true));
    Assert::exception(static fn () => $writer->createHistorical([$check('B2')]), InvalidArgumentException::class);
} finally {
    Propel::getServiceContainer()->closeConnections();
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
