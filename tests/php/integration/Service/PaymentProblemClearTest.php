<?php

declare(strict_types=1);

use ChurchCRM\dto\PledgeGroupInput;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Service\FinanceAuditService;
use ChurchCRM\Service\PledgeWriter;
use ChurchCRM\Utils\SQLUtils;
use ChurchCRM\view\FinanceHistoryPresenter;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'payment_problem_clear_test_' . bin2hex(random_bytes(6));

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
    $db->exec("INSERT INTO donationfund_fun (fun_ID, fun_Active, fun_Name, fun_Order) VALUES (2, 'true', 'Missions', 2)");
    $db->exec("INSERT INTO deposit_dep (dep_ID, dep_Date, dep_Comment, dep_EnteredBy, dep_Closed, dep_Type) VALUES (5, '2026-03-01', 'Sunday', 1, 0, 'Bank')");

    $writer = new PledgeWriter(1);
    $split = static fn (string $type, ?int $depositId): PledgeGroupInput => new PledgeGroupInput(
        type: $type,
        familyId: 10,
        date: '2026-03-01',
        funds: [
            ['fundId' => 1, 'amount' => 60.0, 'nonDeductible' => 0.0, 'comment' => ''],
            ['fundId' => 2, 'amount' => 40.0, 'nonDeductible' => 0.0, 'comment' => ''],
        ],
        method: 'CASH',
        depositId: $depositId,
    );
    $groupKey = $writer->create($split(Pledge::TYPE_PAYMENT, 5));
    $flaggedRows = static fn (): int => (int) $db->query("SELECT COUNT(*) FROM pledge_plg WHERE plg_Problem = 1 AND plg_GroupKey = " . $db->quote($groupKey))->fetchColumn();
    $clears = static fn (): array => $db->query("SELECT faud_ActorPerId, faud_Before, faud_After FROM finance_audit_faud WHERE faud_Action = 'payment.problem-clear'")->fetchAll(PDO::FETCH_NUM);

    // Older data flagged one fund row of the split payment; its deposit has since closed.
    $db->exec("UPDATE pledge_plg SET plg_Problem = 1 WHERE plg_fundID = 2 AND plg_GroupKey = " . $db->quote($groupKey));
    $db->exec('UPDATE deposit_dep SET dep_Closed = 1 WHERE dep_ID = 5');
    Assert::same([$groupKey], PledgeQuery::flaggedPaymentKeys([$groupKey]));

    // A blank or overlong note clears nothing.
    Assert::exception(static fn () => $writer->clearProblem($groupKey, " \u{00A0}\u{FEFF} "), UnexpectedValueException::class, 'Enter what you checked before clearing the problem flag.');
    Assert::exception(static fn () => $writer->clearProblem($groupKey, str_repeat('a', PledgeWriter::MAX_PROBLEM_NOTE + 1)), UnexpectedValueException::class, 'The note must be 200 characters or fewer.');
    Assert::same(1, $flaggedRows());

    // Clearing works on the closed deposit and clears every row of the payment in one step, with one audit entry.
    $writer->clearProblem($groupKey, '  Matched the bank statement ');
    Assert::same(0, $flaggedRows());
    Assert::same([], PledgeQuery::flaggedPaymentKeys([$groupKey]));
    Assert::same(['60.00', '40.00'], $db->query("SELECT plg_amount FROM pledge_plg WHERE plg_GroupKey = " . $db->quote($groupKey) . ' ORDER BY plg_fundID')->fetchAll(PDO::FETCH_COLUMN));
    Assert::equal([[
        1,
        ['problem' => true, 'flaggedFunds' => ['Missions']],
        ['problem' => false, 'note' => 'Matched the bank statement'],
    ]], array_map(static fn (array $row): array => [(int) $row[0], json_decode($row[1], true), json_decode($row[2], true)], $clears()));

    // The payment's history names who cleared it, which fund was flagged and what they checked.
    $history = (new FinanceHistoryPresenter())->present((new FinanceAuditService())->history(FinanceAuditService::ENTITY_PLEDGE_GROUP, $groupKey));
    Assert::same(['Recorded', 'Problem flag cleared'], array_column($history, 'label'));
    Assert::same('Church Admin', $history[1]['actor']);
    Assert::same(['Flagged funds: Missions', 'What was checked: Matched the bank statement'], $history[1]['lines']);

    // A payment that is not flagged, an unknown key and a pledge are refused.
    Assert::exception(static fn () => $writer->clearProblem($groupKey, 'Again'), DomainException::class, 'This payment is not flagged as a problem.');
    Assert::exception(static fn () => $writer->clearProblem('no-such-key', 'Checked'), InvalidArgumentException::class);
    $pledgeKey = $writer->create($split(Pledge::TYPE_PLEDGE, null));
    $db->exec("UPDATE pledge_plg SET plg_Problem = 1 WHERE plg_GroupKey = " . $db->quote($pledgeKey));
    Assert::exception(static fn () => $writer->clearProblem($pledgeKey, 'Checked'), InvalidArgumentException::class);
    Assert::count(1, $clears());
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
