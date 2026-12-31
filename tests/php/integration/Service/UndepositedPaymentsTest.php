<?php

declare(strict_types=1);

use ChurchCRM\dto\PledgeGroupInput;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\Service\PledgeWriter;
use ChurchCRM\Service\UndepositedPaymentService;
use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'undeposited_payments_test_' . bin2hex(random_bytes(6));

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
    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_fam_ID, per_DateEntered) VALUES (20, 'Ann', 'Smith', 10, NOW())");
    $db->exec("INSERT INTO donationfund_fun (fun_ID, fun_Active, fun_Name, fun_Description, fun_Order) VALUES (2, 'true', 'Building Fund', '', 2)");
    $db->exec("INSERT INTO deposit_dep (dep_ID, dep_Date, dep_Comment, dep_EnteredBy, dep_Closed, dep_Type) VALUES (5, '2026-12-28', 'Open', 1, 0, 'Bank'), (6, '2026-12-21', 'Closed', 1, 1, 'Bank')");
    $db->exec("INSERT INTO import_batch (id, source_file, created_at) VALUES (1, 'history.csv', NOW())");

    $writer = new PledgeWriter(1);
    $gift = static fn (string $date, array $amounts, ?int $familyId = 10, ?int $depositId = null, string $type = Pledge::TYPE_PAYMENT, ?int $personId = null): PledgeGroupInput => new PledgeGroupInput(
        type: $type,
        familyId: $familyId,
        date: $date,
        funds: array_map(static fn (int $fundId, float $amount): array => ['fundId' => $fundId, 'amount' => $amount, 'nonDeductible' => 0.0, 'comment' => ''], array_keys($amounts), $amounts),
        method: 'CASH',
        depositId: $depositId,
        personId: $personId,
        personGiven: $personId !== null,
    );
    $old = $writer->create($gift('2015-03-01', [1 => 40.0]));
    $split = $writer->create($gift('2026-11-09', [1 => 30.0, 2 => 20.0]));
    $anonymous = $writer->create($gift('2026-11-16', [1 => 25.0], null));
    $person = $writer->create($gift('2026-11-23', [1 => 15.0], 10, null, Pledge::TYPE_PAYMENT, 20));
    $deposited = $writer->create($gift('2026-12-01', [1 => 60.0], 10, 5));
    $partial = $writer->create($gift('2026-11-30', [1 => 10.0, 2 => 5.0]));
    $db->prepare('UPDATE pledge_plg SET plg_depID = 5 WHERE plg_GroupKey = ? AND plg_fundID = 2')->execute([$partial]);
    $pledge = $writer->create($gift('2026-01-01', [1 => 500.0], 10, null, Pledge::TYPE_PLEDGE));
    $imported = $writer->create($gift('2014-06-01', [1 => 90.0]), true);
    $db->prepare('UPDATE pledge_plg SET import_batch_id = 1 WHERE plg_GroupKey = ?')->execute([$imported]);

    $service = new UndepositedPaymentService();
    $keys = static fn (array $listing): array => array_column($listing['payments'], 'groupKey');

    // One entry per payment from any year, oldest first; imported history waits for the switch.
    $listing = $service->list();
    Assert::same([$old, $split, $anonymous, $person], $keys($listing));
    Assert::same(4, $listing['count']);
    Assert::same(1, $listing['importedHidden']);
    Assert::same(5000, $listing['payments'][1]['cents']);
    Assert::same(['General Fund', 'Building Fund'], $listing['payments'][1]['funds']);
    Assert::true($listing['payments'][2]['anonymous']);
    Assert::same('Ann Smith', $listing['payments'][3]['givenBy']);
    Assert::same('Smith', $listing['payments'][0]['givenBy']);

    $withImported = $service->list('', '', true);
    Assert::same([$imported, $old, $split, $anonymous, $person], $keys($withImported));
    Assert::true($withImported['payments'][0]['imported']);
    Assert::same(0, $withImported['importedHidden']);
    Assert::same([$split, $anonymous], $keys($service->list('2026-01-01', '2026-11-20')));
    Assert::same(4, $service->summary()['count']);

    $depositOf = static fn (string $key): array => array_map(
        static fn ($id): ?int => $id === null ? null : (int) $id,
        $db->query('SELECT plg_depID FROM pledge_plg WHERE plg_GroupKey = ' . $db->quote($key) . ' ORDER BY plg_plgID')->fetchAll(PDO::FETCH_COLUMN)
    );
    $updates = static fn (): int => (int) $db->query("SELECT COUNT(*) FROM finance_audit_faud WHERE faud_Action = 'payment.update'")->fetchColumn();

    // Each refusal leaves every payment where it was.
    Assert::exception(static fn () => $writer->addToDeposit(6, [$old]), DomainException::class, 'Cannot add a payment to a closed deposit');
    Assert::exception(static fn () => $writer->addToDeposit(5, [$old, $imported]), UnexpectedValueException::class);
    Assert::exception(static fn () => $writer->addToDeposit(5, [$old, $pledge]), UnexpectedValueException::class);
    Assert::exception(static fn () => $writer->addToDeposit(5, [$old, $deposited]), DomainException::class);
    Assert::exception(static fn () => $writer->addToDeposit(5, [$old, $partial]), DomainException::class);
    Assert::exception(static fn () => $writer->addToDeposit(5, [$old, 'no|such|key']), InvalidArgumentException::class);
    Assert::exception(static fn () => $writer->addToDeposit(99, [$old]), InvalidArgumentException::class);
    Assert::exception(static fn () => $writer->addToDeposit(5, []), UnexpectedValueException::class);
    Assert::same([null], $depositOf($old));
    Assert::same([null, null], $depositOf($split));
    Assert::same(0, $updates());

    // Both payments go on the deposit together, each with its own history entry.
    Assert::same(2, $writer->addToDeposit(5, [$split, $old]));
    Assert::same([5], $depositOf($old));
    Assert::same([5, 5], $depositOf($split));
    $entries = $db->query("SELECT faud_EntityId, faud_ActorPerID, faud_Before, faud_After FROM finance_audit_faud WHERE faud_Action = 'payment.update' ORDER BY faud_EntityId")->fetchAll(PDO::FETCH_ASSOC);
    Assert::same([$old, $split], array_column($entries, 'faud_EntityId'));
    foreach ($entries as $entry) {
        Assert::same(1, (int) $entry['faud_ActorPerID']);
        Assert::same([null], array_unique(array_column(json_decode($entry['faud_Before'], true), 'depositId')));
        Assert::same([5], array_unique(array_column(json_decode($entry['faud_After'], true), 'depositId')));
    }
    Assert::same([$anonymous, $person], $keys($service->list()));
    Assert::exception(static fn () => $writer->addToDeposit(5, [$old]), DomainException::class, 'This payment is already on a deposit.');
} finally {
    Propel::getServiceContainer()->closeConnections();
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
