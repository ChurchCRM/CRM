<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\Plugin\Hook\HookManager;
use ChurchCRM\Plugin\Hooks;
use ChurchCRM\Service\DemoGivingService;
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
        (10, 'Smith', '1 Oak St', '64101', NOW()), (20, 'Jones', '2 Elm St', '64102', NOW()), (30, 'Brown', '3 Ash St', '64103', NOW())");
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

    // The same households, funds and day give the same gifts.
    $db->exec('DELETE FROM pledge_plg');
    $db->exec('DELETE FROM deposit_dep');
    $db->exec('DELETE FROM finance_audit_faud');
    Assert::same($counts, $import());
    Assert::same($first, $rows());
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
