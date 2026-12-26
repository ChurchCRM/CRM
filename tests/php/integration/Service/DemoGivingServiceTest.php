<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\Plugin\Hook\HookManager;
use ChurchCRM\Plugin\Hooks;
use ChurchCRM\Service\DemoGivingService;
use ChurchCRM\Service\PledgeWriter;
use ChurchCRM\Utils\FiscalYearUtils;
use ChurchCRM\Utils\SQLUtils;
use DateTimeImmutable;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'demo_giving_test_' . bin2hex(random_bytes(6));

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
    SystemURLs::init('', ['http://localhost/'], APP_ROOT);
    SystemConfig::init();

    $db->exec("INSERT INTO donationfund_fun (fun_ID, fun_Active, fun_Name, fun_Description, fun_Order) VALUES
        (2, 'true', 'Missions & Outreach', '', 2), (3, 'true', 'Building Fund', '', 3), (4, 'true', 'Benevolence', '', 4), (5, 'true', 'Youth Ministry', '', 5)");
    $db->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_Address1, fam_Zip, fam_DateEntered) VALUES
        (10, 'Smith', '1 Oak St', '64101', NOW()), (20, 'Jones', '2 Elm St', '64102', NOW()), (30, 'Brown', '3 Ash St', '64103', NOW()),
        (40, 'Davis', '4 Pine St', '64104', NOW()), (50, 'Moore', '5 Cedar St', '64105', NOW()), (60, 'Clark', '6 Birch St', '64106', NOW())");
    $funds = ['General Fund' => 1, 'Missions & Outreach' => 2, 'Building Fund' => 3, 'Benevolence' => 4, 'Youth Ministry' => 5];
    $today = new DateTimeImmutable('2026-02-18');
    $con = Propel::getWriteConnection('default');

    $hooks = [];
    foreach ([Hooks::DONATION_RECEIVED, Hooks::GIFT_RECORDED] as $hook) {
        HookManager::addAction($hook, function () use (&$hooks, $hook): void {
            $hooks[] = $hook;
        });
    }
    $import = static function () use ($funds, $today, $con): array {
        $writer = new PledgeWriter(1);
        $counts = (new DemoGivingService($writer))->import(FamilyQuery::create()->find()->getArrayCopy('Id'), $funds, $today, $con);
        $writer->releaseHooks();

        return $counts;
    };
    $rows = static fn (): array => $db->query(
        'SELECT plg_FamID, plg_fundID, plg_FYID, plg_date, plg_PledgeOrPayment, plg_amount, plg_installment_amount, plg_method, plg_schedule, (plg_depID IS NOT NULL) AS deposited
         FROM pledge_plg ORDER BY plg_date, plg_PledgeOrPayment, plg_FamID, plg_fundID'
    )->fetchAll(PDO::FETCH_ASSOC);

    // Every gift goes through the writer: audited once as created, within its amount rules, and announced to no one.
    $counts = $import();
    Assert::true($counts['pledges'] > 0 && $counts['payments'] > 0 && $counts['deposits'] > 0);
    Assert::same([], $hooks);
    $first = $rows();
    Assert::same($counts['pledges'] + $counts['payments'], count($first));
    foreach ($first as $row) {
        Assert::true((float) $row['plg_amount'] >= 0.01 && (float) $row['plg_amount'] <= PledgeWriter::MAX_AMOUNT);
        Assert::same($row['plg_PledgeOrPayment'] === 'Payment' ? '1' : '0', (string) $row['deposited']);
    }
    $groups = (int) $db->query('SELECT COUNT(DISTINCT plg_GroupKey) FROM pledge_plg')->fetchColumn();
    $created = $db->query("SELECT faud_Action, COUNT(*) FROM finance_audit_faud WHERE faud_EntityType = 'pledge_group' GROUP BY faud_Action")->fetchAll(PDO::FETCH_KEY_PAIR);
    Assert::same($groups, (int) ($created['pledge.create'] ?? 0) + (int) ($created['payment.create'] ?? 0));
    Assert::same(2, count($created));

    // A reload adds nothing.
    Assert::same(['pledges' => 0, 'deposits' => 0, 'payments' => 0], $import());
    Assert::same($first, $rows());
    Assert::same([], $hooks);

    // A family's own payment on a Sunday stands in for its demo offering: the reload neither moves its
    // fiscal year nor files that Sunday's demo offerings in its deposit, even when it sits in a demo deposit.
    $lastSunday = $db->query("SELECT MAX(plg_date) FROM pledge_plg WHERE plg_PledgeOrPayment = 'Payment'")->fetchColumn();
    $lastFamily = (int) $db->query("SELECT MIN(plg_FamID) FROM pledge_plg WHERE plg_PledgeOrPayment = 'Payment' AND plg_date = '$lastSunday'")->fetchColumn();
    $db->exec("UPDATE pledge_plg SET plg_FYID = 1, plg_GroupKey = 'treasurer-demo-deposit' WHERE plg_FamID = $lastFamily AND plg_date = '$lastSunday' AND plg_PledgeOrPayment = 'Payment'");
    $sunday = $db->query("SELECT MIN(plg_date) FROM pledge_plg WHERE plg_PledgeOrPayment = 'Payment'")->fetchColumn();
    $family = (int) $db->query("SELECT MIN(plg_FamID) FROM pledge_plg WHERE plg_PledgeOrPayment = 'Payment' AND plg_date = '$sunday'")->fetchColumn();
    $offered = (int) $db->query("SELECT COUNT(DISTINCT plg_FamID) FROM pledge_plg WHERE plg_PledgeOrPayment = 'Payment' AND plg_date = '$sunday'")->fetchColumn();
    Assert::true($offered > 1);
    $db->exec("DELETE FROM pledge_plg WHERE plg_PledgeOrPayment = 'Payment' AND plg_date = '$sunday'");
    $db->exec("DELETE FROM deposit_dep WHERE dep_Date = '$sunday'");
    $db->exec("INSERT INTO deposit_dep (dep_ID, dep_Date, dep_Comment, dep_Closed, dep_Type) VALUES (900, '$sunday', 'Counted by the treasurer', 0, 'Bank')");
    $db->exec("INSERT INTO pledge_plg (plg_FamID, plg_FYID, plg_date, plg_amount, plg_method, plg_PledgeOrPayment, plg_fundID, plg_depID, plg_NonDeductible, plg_GroupKey)
        VALUES ($family, 1, '$sunday', 75.00, 'CASH', 'Payment', 1, 900, 0, 'treasurer-entry')");
    $reload = $import();
    Assert::same([0, 1], [$reload['pledges'], $reload['deposits']]);
    Assert::true($reload['payments'] > 0);
    Assert::same(
        [['plg_FYID' => 1, 'plg_depID' => 900, 'plg_GroupKey' => 'treasurer-entry']],
        $db->query("SELECT plg_FYID, plg_depID, plg_GroupKey FROM pledge_plg WHERE plg_FamID = $family AND plg_date = '$sunday' AND plg_PledgeOrPayment = 'Payment'")->fetchAll(PDO::FETCH_ASSOC),
    );
    Assert::same([1], array_map(intval(...), $db->query("SELECT DISTINCT plg_FYID FROM pledge_plg WHERE plg_GroupKey = 'treasurer-demo-deposit'")->fetchAll(PDO::FETCH_COLUMN)));
    Assert::same(['1', '0'], [
        (string) $db->query('SELECT COUNT(*) FROM pledge_plg WHERE plg_depID = 900')->fetchColumn(),
        (string) $db->query('SELECT dep_Closed FROM deposit_dep WHERE dep_ID = 900')->fetchColumn(),
    ]);

    // An offering the earlier importer recorded keeps its demo key when Finance corrects its date, and stays the
    // family's offering for the Sunday it was generated for.
    $legacySunday = $db->query("SELECT MIN(plg_date) FROM pledge_plg WHERE plg_PledgeOrPayment = 'Payment' AND plg_date > '$sunday'")->fetchColumn();
    $legacy = $db->query("SELECT f.fam_ID, f.fam_Name, f.fam_Address1, f.fam_Address2, f.fam_Zip FROM family_fam f
        JOIN pledge_plg p ON p.plg_FamID = f.fam_ID WHERE p.plg_PledgeOrPayment = 'Payment' AND p.plg_date = '$legacySunday' ORDER BY f.fam_ID LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $household = hash('sha256', implode('|', [$legacy['fam_Name'], $legacy['fam_Address1'], $legacy['fam_Address2'], $legacy['fam_Zip']]));
    $legacyKey = hash('sha256', "demo payment|$household|$legacySunday");
    $db->exec("UPDATE pledge_plg SET plg_GroupKey = '$legacyKey', plg_FYID = 1, plg_date = DATE_ADD(plg_date, INTERVAL 1 DAY)
        WHERE plg_FamID = {$legacy['fam_ID']} AND plg_date = '$legacySunday' AND plg_PledgeOrPayment = 'Payment'");
    Assert::same(['pledges' => 0, 'deposits' => 0, 'payments' => 0], $import());
    Assert::same('0', (string) $db->query("SELECT COUNT(*) FROM pledge_plg WHERE plg_FamID = {$legacy['fam_ID']} AND plg_date = '$legacySunday' AND plg_PledgeOrPayment = 'Payment'")->fetchColumn());
    $movedDate = (new DateTimeImmutable($legacySunday))->modify('+1 day')->format('Y-m-d');
    Assert::same(
        [FiscalYearUtils::getFiscalYearIdForDate($movedDate)],
        array_map(intval(...), $db->query("SELECT DISTINCT plg_FYID FROM pledge_plg WHERE plg_GroupKey = '$legacyKey'")->fetchAll(PDO::FETCH_COLUMN)),
    );

    // An offering the writer recorded keeps its group key, naming the family and Sunday, when Finance corrects its date.
    $writerSunday = $db->query("SELECT MIN(plg_date) FROM pledge_plg WHERE plg_PledgeOrPayment = 'Payment' AND plg_date > '$legacySunday' AND DAYOFWEEK(plg_date) = 1")->fetchColumn();
    $writerFamily = (int) $db->query("SELECT MIN(plg_FamID) FROM pledge_plg WHERE plg_PledgeOrPayment = 'Payment' AND plg_date = '$writerSunday'")->fetchColumn();
    $db->exec("UPDATE pledge_plg SET plg_date = DATE_ADD(plg_date, INTERVAL 1 DAY) WHERE plg_FamID = $writerFamily AND plg_date = '$writerSunday' AND plg_PledgeOrPayment = 'Payment'");
    Assert::same(['pledges' => 0, 'deposits' => 0, 'payments' => 0], $import());
    Assert::same('0', (string) $db->query("SELECT COUNT(*) FROM pledge_plg WHERE plg_FamID = $writerFamily AND plg_date = '$writerSunday' AND plg_PledgeOrPayment = 'Payment'")->fetchColumn());

    // An earlier offering still on its Sunday has its fiscal year corrected and lends its deposit to that Sunday.
    $keptSunday = $db->query("SELECT MIN(plg_date) FROM pledge_plg WHERE plg_PledgeOrPayment = 'Payment' AND plg_date > '$writerSunday' AND DAYOFWEEK(plg_date) = 1")->fetchColumn();
    $kept = $db->query("SELECT f.fam_ID, f.fam_Name, f.fam_Address1, f.fam_Address2, f.fam_Zip, p.plg_FYID, p.plg_depID FROM family_fam f
        JOIN pledge_plg p ON p.plg_FamID = f.fam_ID WHERE p.plg_PledgeOrPayment = 'Payment' AND p.plg_date = '$keptSunday' ORDER BY f.fam_ID LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $keptKey = hash('sha256', 'demo payment|' . hash('sha256', implode('|', [$kept['fam_Name'], $kept['fam_Address1'], $kept['fam_Address2'], $kept['fam_Zip']])) . "|$keptSunday");
    $db->exec("UPDATE pledge_plg SET plg_GroupKey = '$keptKey', plg_FYID = 1 WHERE plg_FamID = {$kept['fam_ID']} AND plg_date = '$keptSunday' AND plg_PledgeOrPayment = 'Payment'");
    $db->exec("DELETE FROM pledge_plg WHERE plg_date = '$keptSunday' AND plg_PledgeOrPayment = 'Payment' AND plg_FamID <> {$kept['fam_ID']}");
    $db->exec("UPDATE deposit_dep SET dep_Comment = 'Counted earlier' WHERE dep_ID = {$kept['plg_depID']}");
    $reload = $import();
    Assert::same([0, 0], [$reload['pledges'], $reload['deposits']]);
    Assert::true($reload['payments'] > 0);
    Assert::same(
        [['plg_FYID' => $kept['plg_FYID'], 'plg_depID' => $kept['plg_depID']]],
        $db->query("SELECT DISTINCT plg_FYID, plg_depID FROM pledge_plg WHERE plg_date = '$keptSunday' AND plg_PledgeOrPayment = 'Payment'")->fetchAll(PDO::FETCH_ASSOC),
    );

    $db->exec('DELETE FROM pledge_plg');
    $db->exec('DELETE FROM deposit_dep');
    $db->exec('DELETE FROM finance_audit_faud');
    Assert::same($counts, $import());
    Assert::same($first, $rows());
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
