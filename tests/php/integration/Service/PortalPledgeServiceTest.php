<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Portal\PortalPledgeService;
use ChurchCRM\Portal\PortalSelfServiceException;
use ChurchCRM\Service\GivingScope;
use ChurchCRM\Service\PledgeProgressService;
use ChurchCRM\Utils\FiscalYearUtils;
use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'portal_pledge_test_' . bin2hex(random_bytes(6));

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

    $db->exec("INSERT INTO donationfund_fun (fun_ID, fun_Active, fun_Name, fun_Description, fun_Order) VALUES (2, 'true', 'Building', '', 2)");
    $db->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered) VALUES (10, 'Smith', NOW()), (20, 'Jones', NOW())");
    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_fam_ID, per_fmr_ID, per_DateEntered) VALUES
        (101, 'Ann', 'Smith', 10, 1, NOW()), (102, 'Bob', 'Smith', 10, 2, NOW()), (201, 'Cal', 'Jones', 20, 1, NOW())");

    $person = static fn (int $id) => PersonQuery::create()->findPk($id);
    $portal = static fn (int $id): PortalPledgeService => new PortalPledgeService($person($id), GivingScope::forPerson($person($id)));
    $row = static fn (int $pledgeId): array => $db->query("SELECT * FROM pledge_plg WHERE plg_plgID = $pledgeId")->fetch(PDO::FETCH_ASSOC);
    $refusal = static function (callable $write): PortalSelfServiceException {
        return Assert::exception($write, PortalSelfServiceException::class);
    };

    $fy = FiscalYearUtils::getFiscalYearDatesById(FiscalYearUtils::getCurrentFiscalYearId());
    $month = static fn (int $months): string => (new DateTimeImmutable($fy['startDate']))->modify("+$months months")->format('Y-m-d');
    $monthly = static fn (int $fund, float $amount, ?string $end): array => [
        'owner'    => PortalPledgeService::OWNER_ME,
        'schedule' => 'Monthly',
        'start'    => $fy['startDate'],
        'end'      => $end,
        'funds'    => [['fund' => $fund, 'amount' => $amount]],
    ];

    // A head of household sees what is recorded to the family; anyone else sees only their own.
    $ann = GivingScope::forPerson($person(101));
    $bob = GivingScope::forPerson($person(102));
    Assert::true($ann->household);
    Assert::false($bob->household);

    // One pledge per owner, fund and year.
    $card = $portal(102)->create($monthly(1, 10.0, $month(5)));
    Assert::same(60.0, $card['pledged']);
    Assert::same(409, $refusal(fn () => $portal(102)->create($monthly(1, 15.0, null)))->getStatus());
    Assert::same(1, PledgeQuery::create()->filterByPerId(102)->filterByFundId(1)->count());
    Assert::true($ann->canSee(PledgeQuery::create()->findPk($card['id'])));
    Assert::false(GivingScope::forPerson($person(201))->canSee(PledgeQuery::create()->findPk($card['id'])));
    Assert::true($bob->canSee(PledgeQuery::create()->findPk($card['id'])));

    // Ending never adds gifts; an earlier cutoff shortens the pledge.
    Assert::same(60.0, $portal(102)->end($card['id'], $fy['endDate'])['pledged']);
    Assert::same($month(5), $row($card['id'])['plg_last_installment']);

    // An End that loaded the pledge before another request ended it still caps at what that request wrote.
    Propel::enableInstancePooling();
    $portal(102)->cards();
    $endedElsewhere = $month(2);
    $db->exec("UPDATE pledge_plg SET plg_last_installment = '$endedElsewhere', plg_amount = 30 WHERE plg_plgID = {$card['id']}");
    Assert::same(30.0, $portal(102)->end($card['id'], $month(4))['pledged']);
    Assert::same($endedElsewhere, $row($card['id'])['plg_last_installment']);
    Propel::disableInstancePooling();
    Assert::same(30.0, $portal(102)->end($card['id'], $month(2))['pledged']);
    Assert::true($portal(102)->end($card['id'], '')['pledged'] <= 30.0);
    Assert::true($portal(102)->end($card['id'], null)['pledged'] <= 30.0);

    // A member's edit keeps what the office entered on the allocation.
    $db->exec("UPDATE pledge_plg SET plg_NonDeductible = 5, plg_comment = 'Office note' WHERE plg_plgID = {$card['id']}");
    $portal(102)->update($card['id'], $monthly(1, 20.0, $month(2)));
    $saved = $row($card['id']);
    Assert::same('60.00', $saved['plg_amount']);
    Assert::same('5.00', $saved['plg_NonDeductible']);
    Assert::same('Office note', $saved['plg_comment']);

    // After a move, an edit keeps the family the pledge is recorded to.
    $db->exec('UPDATE person_per SET per_fam_ID = 20, per_fmr_ID = 2 WHERE per_ID = 102');
    $portal(102)->update($card['id'], $monthly(1, 25.0, $month(2)));
    Assert::same('10', (string) $row($card['id'])['plg_FamID']);
    Assert::same('102', (string) $row($card['id'])['plg_PerID']);

    // A gift counts toward the giver's own pledge, whichever family that pledge is recorded to.
    $own = $portal(102)->create($monthly(2, 10.0, $month(2)));
    Assert::same('20', (string) $row($own['id'])['plg_FamID']);
    $household = $portal(101)->create(['owner' => PortalPledgeService::OWNER_HOUSEHOLD] + $monthly(2, 50.0, $month(2)));
    $fyId = FiscalYearUtils::getCurrentFiscalYearId();
    $db->exec("INSERT INTO pledge_plg (plg_FamID, plg_PerID, plg_FYID, plg_date, plg_amount, plg_PledgeOrPayment, plg_fundID, plg_NonDeductible, plg_GroupKey)
        VALUES (10, 102, $fyId, '{$fy['startDate']}', 10, 'Payment', 2, 0, 'gift-bob'), (10, NULL, $fyId, '{$fy['startDate']}', 25, 'Payment', 2, 0, 'gift-family')");
    $progress = new PledgeProgressService();
    $householdLine = array_values($progress->progress(PledgeQuery::create()->filterByGroupKey(PledgeQuery::create()->findPk($household['id'])->getGroupKey())->find()))[0];
    Assert::same(25.0, $householdLine['given']);
    $ownLine = array_values($progress->progress(PledgeQuery::create()->filterByGroupKey(PledgeQuery::create()->findPk($own['id'])->getGroupKey())->find()))[0];
    Assert::same(10.0, $ownLine['given']);
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
