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

    // MariaDB with snapshot isolation refuses a write whose rows changed after its first read (409);
    // MySQL reads the new rows under the locks and refuses for what it finds there.
    $snapshotIsolation = strcasecmp((string) ($db->query("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'")->fetch(PDO::FETCH_NUM)[1] ?? 'OFF'), 'ON') === 0;
    $changed = static fn (int $status): int => $snapshotIsolation ? 409 : $status;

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

    // One pledge per owner, fund and year; the refusal names the fiscal year it is for.
    $secondPledge = static fn (int $fyId): string => sprintf(
        'You already have a pledge for General Fund in the fiscal year %s. Edit that pledge instead.',
        PortalPledgeService::fiscalYear($fyId)['label']
    );
    $card = $portal(102)->create($monthly(1, 10.0, $month(5)));
    Assert::same(60.0, $card['pledged']);
    $second = $refusal(fn () => $portal(102)->create($monthly(1, 15.0, null)));
    Assert::same(409, $second->getStatus());
    Assert::same($secondPledge(FiscalYearUtils::getCurrentFiscalYearId()), $second->getMessage());
    Assert::same(1, PledgeQuery::create()->filterByPerId(102)->filterByFundId(1)->count());
    $nextYearFy = FiscalYearUtils::getCurrentFiscalYearId() + 1;
    $nextYearStart = FiscalYearUtils::getFiscalYearDatesById($nextYearFy)['startDate'];
    $nextYearOnce = static fn (float $amount): array => ['owner' => PortalPledgeService::OWNER_ME, 'schedule' => 'Once', 'start' => $nextYearStart, 'end' => null, 'funds' => [['fund' => 1, 'amount' => $amount]]];
    $nextYearCard = $portal(102)->create($nextYearOnce(12.0));
    $secondNextYear = $refusal(fn () => $portal(102)->create($nextYearOnce(14.0)));
    Assert::same(409, $secondNextYear->getStatus());
    Assert::same($secondPledge($nextYearFy), $secondNextYear->getMessage());
    $portal(102)->delete($nextYearCard['id']);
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

    // A non-deductible amount outside the pledge sends the member to the office and leaves the pledge as it was.
    $db->exec("UPDATE pledge_plg SET plg_NonDeductible = -5 WHERE plg_plgID = {$card['id']}");
    $before = $row($card['id']);
    foreach ([fn () => $portal(102)->update($card['id'], $monthly(1, 20.0, $month(2))), fn () => $portal(102)->end($card['id'], $month(1))] as $write) {
        $outside = $refusal($write);
        Assert::same(409, $outside->getStatus());
        Assert::same('Contact the church office to change this pledge', $outside->getMessage());
        Assert::same($before, $row($card['id']));
    }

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

    // Who may change a pledge is checked again under the locks: the office moved it to Cal after Bob loaded it.
    $groupOf = static fn (int $pledgeId): string => (string) $row($pledgeId)['plg_GroupKey'];
    Propel::enableInstancePooling();
    $portal(102)->cards();
    $con = Propel::getConnection();
    $con->beginTransaction();
    PledgeQuery::create()->count($con);
    $db->exec("UPDATE pledge_plg SET plg_PerID = 201, plg_FamID = 20 WHERE plg_GroupKey = '{$groupOf($card['id'])}'");
    Assert::same($changed(403), $refusal(fn () => $portal(102)->update($card['id'], $monthly(1, 25.0, $month(2))))->getStatus());
    $con->rollBack();
    Assert::same(404, $refusal(fn () => $portal(102)->update($card['id'], $monthly(1, 25.0, $month(2))))->getStatus());
    Propel::disableInstancePooling();
    $db->exec("UPDATE pledge_plg SET plg_PerID = 102, plg_FamID = 10 WHERE plg_GroupKey = '{$groupOf($card['id'])}'");

    // A head of household made a spouse after the page loaded can no longer change the household pledge.
    $annAsHead = $portal(101);
    $db->exec('UPDATE person_per SET per_fmr_ID = 2 WHERE per_ID = 101');
    Assert::same(403, $refusal(fn () => $annAsHead->update($household['id'], $monthly(2, 40.0, $month(2))))->getStatus());
    $db->exec('UPDATE person_per SET per_fmr_ID = 1 WHERE per_ID = 101');

    // A change that leaves the total below the office's non-deductible amount goes to the office.
    $db->exec("UPDATE pledge_plg SET plg_NonDeductible = 25 WHERE plg_plgID = {$own['id']}");
    Assert::same(409, $refusal(fn () => $portal(102)->end($own['id'], $fy['startDate']))->getStatus());
    Assert::same('30.00', $row($own['id'])['plg_amount']);
    $db->exec("UPDATE pledge_plg SET plg_NonDeductible = 0 WHERE plg_plgID = {$own['id']}");

    // An edit keeps the pledge's fiscal year and a fund the office has since closed; a one-time pledge has nothing to end.
    $nextFy = $fyId + 1;
    $db->exec("INSERT INTO donationfund_fun (fun_ID, fun_Active, fun_Name, fun_Description, fun_Order) VALUES (3, 'false', 'Missions', '', 3)");
    $db->exec("INSERT INTO pledge_plg (plg_FamID, plg_PerID, plg_FYID, plg_date, plg_amount, plg_schedule, plg_PledgeOrPayment, plg_fundID, plg_NonDeductible, plg_GroupKey)
        VALUES (20, 102, $nextFy, '{$month(1)}', 40, 'Once', 'Pledge', 3, 0, 'office-next')");
    $officeNext = (int) $db->query("SELECT plg_plgID FROM pledge_plg WHERE plg_GroupKey = 'office-next'")->fetchColumn();
    $once = static fn (int $fund, float $amount, string $start): array => ['owner' => PortalPledgeService::OWNER_ME, 'schedule' => 'Once', 'start' => $start, 'end' => null, 'funds' => [['fund' => $fund, 'amount' => $amount]]];
    Assert::same(45.0, $portal(102)->update($officeNext, $once(3, 45.0, $month(1)))['pledged']);
    Assert::same((string) $nextFy, (string) $row($officeNext)['plg_FYID']);
    Assert::same('3', (string) $row($officeNext)['plg_fundID']);
    Assert::same(409, $refusal(fn () => $portal(102)->end($officeNext, $month(1)))->getStatus());
    Assert::same(400, $refusal(fn () => $portal(102)->update($officeNext, $once(3, 45.0, $month(2))))->getStatus());
    Assert::same('45.00', $row($officeNext)['plg_amount']);

    // A pledge with gifts toward it is ended, not deleted; one without is deleted.
    Assert::same(409, $refusal(fn () => $portal(102)->delete($own['id']))->getStatus());
    $nextYear = FiscalYearUtils::getFiscalYearDatesById($nextFy)['startDate'];
    $spare = $portal(102)->create(['owner' => PortalPledgeService::OWNER_ME, 'schedule' => 'Once', 'start' => $nextYear, 'end' => null, 'funds' => [['fund' => 2, 'amount' => 5.0]]]);
    $spareGroup = $groupOf($spare['id']);
    $portal(102)->delete($spare['id']);
    Assert::same(0, PledgeQuery::create()->filterByGroupKey($spareGroup)->count());

    // A card counts only the pledges and gifts its viewer may see, and a shared line shows once.
    $db->exec("INSERT INTO pledge_plg (plg_FamID, plg_PerID, plg_FYID, plg_date, plg_amount, plg_PledgeOrPayment, plg_fundID, plg_NonDeductible, plg_GroupKey)
        VALUES (20, 102, $fyId, '{$fy['startDate']}', 90, 'Pledge', 1, 0, 'office-bob'), (20, 102, $fyId, '{$fy['startDate']}', 7, 'Payment', 1, 0, 'gift-bob-20')");
    $cardFor = static fn (array $cards, int $pledgeId): ?array => array_values(array_filter($cards, static fn (array $c): bool => $c['id'] === $pledgeId))[0] ?? null;
    $annView = $cardFor($portal(101)->cards(), $card['id']);
    Assert::same(75.0, $annView['pledged']);
    Assert::same(0.0, $annView['given']);
    Assert::false($annView['canEdit']);
    Assert::same([], $portal(101)->gifts($card['id']));
    $bobCards = $portal(102)->cards();
    Assert::same(165.0, $cardFor($bobCards, $card['id'])['pledged']);
    Assert::same(7.0, $cardFor($bobCards, $card['id'])['given']);
    $fundOneLines = array_merge(...array_map(static fn (array $c): array => array_filter($c['lines'], static fn (array $l): bool => $l['fundId'] === 1 && $c['fyId'] === $fyId), $bobCards));
    Assert::count(1, $fundOneLines);
    Assert::count(1, $portal(102)->gifts($card['id']));

    $insert = static fn (string $values) => $db->exec("INSERT INTO pledge_plg (plg_FamID, plg_PerID, plg_FYID, plg_date, plg_amount, plg_schedule, plg_PledgeOrPayment, plg_fundID, plg_NonDeductible, plg_GroupKey) VALUES $values");
    $firstOf = static fn (string $groupKey): int => (int) $db->query("SELECT MIN(plg_plgID) FROM pledge_plg WHERE plg_GroupKey = '$groupKey'")->fetchColumn();

    // A fund the office entered twice in one pledge shows one line, counted once, and stays with the office.
    $insert("(20, 201, $nextFy, '$nextYear', 100, 'Once', 'Pledge', 1, 0, 'office-dup'), (20, 201, $nextFy, '$nextYear', 200, 'Once', 'Pledge', 1, 0, 'office-dup'),
        (20, 201, $nextFy, '$nextYear', 30, 'Once', 'Payment', 1, 0, 'gift-cal')");
    $dup = $cardFor($portal(201)->cards(), $firstOf('office-dup'));
    Assert::count(1, $dup['lines']);
    Assert::same(300.0, $dup['pledged']);
    Assert::same(30.0, $dup['given']);
    Assert::false($dup['canEdit']);

    // A pledge with a row the office turned into a payment counts only its pledge and goes to the office.
    $insert("(20, 102, $nextFy, '$nextYear', 12, 'Once', 'Pledge', 1, 0, 'mixed'), (20, 102, $nextFy, '$nextYear', 5, 'Once', 'Payment', 2, 0, 'mixed')");
    $mixed = $cardFor($portal(102)->cards(), $firstOf('mixed'));
    Assert::same(12.0, $mixed['pledged']);
    Assert::false($mixed['canEdit']);
    Assert::same(403, $refusal(fn () => $portal(102)->update($firstOf('mixed'), $once(1, 12.0, $nextYear)))->getStatus());
    Assert::same('1', (string) $db->query("SELECT COUNT(*) FROM pledge_plg WHERE plg_GroupKey = 'mixed' AND plg_PledgeOrPayment = 'Payment'")->fetchColumn());
    $db->exec("DELETE FROM pledge_plg WHERE plg_GroupKey = 'mixed'");

    // The checks under the locks see what another request committed after this transaction's first read.
    $spare = $portal(102)->create(['owner' => PortalPledgeService::OWNER_ME, 'schedule' => 'Once', 'start' => $nextYear, 'end' => null, 'funds' => [['fund' => 2, 'amount' => 5.0]]]);
    $con->beginTransaction();
    PledgeQuery::create()->count($con);
    $insert("(20, 102, $nextFy, '$nextYear', 8, 'Once', 'Pledge', 2, 0, 'office-sibling')");
    Assert::same($changed(403), $refusal(fn () => $portal(102)->end($spare['id'], $nextYear))->getStatus());
    $con->rollBack();
    $db->exec("DELETE FROM pledge_plg WHERE plg_GroupKey = 'office-sibling'");
    $con->beginTransaction();
    PledgeQuery::create()->count($con);
    $insert("(20, 102, $nextFy, '$nextYear', 3, 'Once', 'Payment', 2, 0, 'late-gift')");
    Assert::same(409, $refusal(fn () => $portal(102)->delete($spare['id']))->getStatus());
    $con->rollBack();
    Assert::same('5.00', $row($spare['id'])['plg_amount']);

    // A group the office split between owners shows each viewer their own row and line, and nobody can change it.
    $insert("(10, NULL, $nextFy, '$nextYear', 40, 'Once', 'Pledge', 2, 0, 'office-mix'), (20, 201, $nextFy, '$nextYear', 50, 'Once', 'Pledge', 2, 0, 'office-mix')");
    $annMix = $cardFor($portal(101)->cards(), $firstOf('office-mix'));
    Assert::same([2], array_column($annMix['lines'], 'fundId'));
    Assert::same(40.0, $annMix['pledged']);
    Assert::same('Smith', $annMix['ownerName']);
    Assert::false($annMix['canEdit']);
    $calRow = (int) $db->query("SELECT MAX(plg_plgID) FROM pledge_plg WHERE plg_GroupKey = 'office-mix'")->fetchColumn();
    $calMix = $cardFor($portal(201)->cards(), $calRow);
    Assert::same(50.0, $calMix['pledged']);
    Assert::false($calMix['canEdit']);
    Assert::same(403, $refusal(fn () => $portal(101)->update($firstOf('office-mix'), ['owner' => PortalPledgeService::OWNER_HOUSEHOLD] + $once(2, 40.0, $nextYear)))->getStatus());
    Assert::same('2', (string) $db->query("SELECT COUNT(*) FROM pledge_plg WHERE plg_GroupKey = 'office-mix'")->fetchColumn());

    // A schedule this page cannot count stays with the office, even with an amount per gift.
    $db->exec("INSERT INTO pledge_plg (plg_FamID, plg_PerID, plg_FYID, plg_date, plg_amount, plg_installment_amount, plg_schedule, plg_PledgeOrPayment, plg_fundID, plg_NonDeductible, plg_GroupKey)
        VALUES (20, 201, $nextFy, '$nextYear', 120, 10, 'Other', 'Pledge', 3, 0, 'office-other')");
    Assert::false($cardFor($portal(201)->cards(), $firstOf('office-other'))['canEdit']);

    // A card's gift list holds the gifts its shown lines count; a line an earlier card shows stays there.
    $insert("(10, NULL, $nextFy, '$nextYear', 20, 'Once', 'Pledge', 2, 0, 'office-ab'), (10, NULL, $nextFy, '$nextYear', 30, 'Once', 'Pledge', 1, 0, 'office-ab'),
        (10, NULL, $nextFy, '$nextYear', 30, 'Once', 'Payment', 2, 0, 'gift-a'), (10, NULL, $nextFy, '$nextYear', 10, 'Once', 'Payment', 1, 0, 'gift-b')");
    $annCards = $portal(101)->cards();
    Assert::same([1], array_column($cardFor($annCards, $firstOf('office-ab'))['lines'], 'fundId'));
    Assert::same(10.0, $cardFor($annCards, $firstOf('office-ab'))['given']);
    Assert::same([10.0], array_column($portal(101)->gifts($firstOf('office-ab')), 'amount'));
    Assert::same([30.0], array_column($portal(101)->gifts($firstOf('office-mix')), 'amount'));

    // Ending keeps the date the pledge was recorded on when its gifts start later.
    $firstGift = (new DateTimeImmutable($nextYear))->modify('+1 month')->format('Y-m-d');
    $lastGift = (new DateTimeImmutable($nextYear))->modify('+11 months')->format('Y-m-d');
    $db->exec("INSERT INTO pledge_plg (plg_FamID, plg_PerID, plg_FYID, plg_date, plg_amount, plg_installment_amount, plg_first_installment, plg_last_installment, plg_schedule, plg_PledgeOrPayment, plg_fundID, plg_NonDeductible, plg_GroupKey)
        VALUES (10, NULL, $nextFy, '$nextYear', 110, 10, '$firstGift', '$lastGift', 'Monthly', 'Pledge', 3, 0, 'office-dated')");
    $cutoff = (new DateTimeImmutable($nextYear))->modify('+5 months')->format('Y-m-d');
    Assert::same(50.0, $portal(101)->end($firstOf('office-dated'), $cutoff)['pledged']);
    Assert::same($nextYear, $row($firstOf('office-dated'))['plg_date']);
    Assert::same($firstGift, $row($firstOf('office-dated'))['plg_first_installment']);
    $toOnce = ['owner' => PortalPledgeService::OWNER_HOUSEHOLD, 'schedule' => 'Once', 'start' => $firstGift, 'end' => null, 'funds' => [['fund' => 3, 'amount' => 50.0]]];
    Assert::same($firstGift, $portal(101)->update($firstOf('office-dated'), $toOnce)['start']);
    Assert::same($firstGift, $row($firstOf('office-dated'))['plg_date']);

    // An edit keeps every fund that gifts count toward.
    $db->exec("DELETE FROM pledge_plg WHERE plg_GroupKey IN ('{$groupOf($spare['id'])}', 'mixed')");
    $both = static fn (array $funds): array => ['owner' => PortalPledgeService::OWNER_ME, 'schedule' => 'Monthly', 'start' => $nextYear, 'end' => null, 'funds' => $funds];
    $twoFunds = $portal(102)->create($both([['fund' => 1, 'amount' => 10.0], ['fund' => 2, 'amount' => 10.0]]));
    Assert::same(409, $refusal(fn () => $portal(102)->update($twoFunds['id'], $both([['fund' => 1, 'amount' => 10.0]])))->getStatus());
    Assert::same('2', (string) $db->query("SELECT COUNT(*) FROM pledge_plg WHERE plg_GroupKey = '{$groupOf($twoFunds['id'])}'")->fetchColumn());
    Assert::same([2], array_column($portal(102)->update($twoFunds['id'], $both([['fund' => 2, 'amount' => 10.0]]))['lines'], 'fundId'));
} finally {
    if (isset($con) && $con->inTransaction()) {
        $con->rollBack();
    }
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
