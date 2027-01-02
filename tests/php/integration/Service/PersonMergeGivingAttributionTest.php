<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Exceptions\PersonDeletionBlockedException;
use ChurchCRM\Exceptions\PersonMergeBlockedException;
use ChurchCRM\model\ChurchCRM\FinanceAuditQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\model\ChurchCRM\TimelineEventQuery;
use ChurchCRM\Service\FinanceAuditService;
use ChurchCRM\Service\GivingAttributionService;
use ChurchCRM\Service\GivingStatementService;
use ChurchCRM\Service\PersonMergeService;
use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'person_merge_giving_test_' . bin2hex(random_bytes(6));

try {
    $admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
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

    // Families & people: admin actor (1 already exists in Install.sql), winner (20) & duplicate (21) in family 10,
    // unrelated person (22) in family 10, plus separate pairs for stale-plan, rollback, and ordinary deletion tests.
    $db->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered) VALUES
        (10, 'Alpha', NOW()), (11, 'Beta', NOW()), (12, 'Gamma', NOW())");
    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_fam_ID, per_fmr_ID, per_DateEntered) VALUES
        (20, 'Jordan', 'Alpha', 10, 1, NOW()),
        (21, 'Jordan', 'Alpha', 10, 2, NOW()),
        (22, 'Taylor', 'Alpha', 10, 3, NOW()),
        (30, 'Morgan', 'Beta', 11, 1, NOW()),
        (31, 'Morgan', 'Beta', 11, 2, NOW()),
        (40, 'Casey', 'Gamma', 12, 1, NOW()),
        (41, 'Casey', 'Gamma', 12, 2, NOW()),
        (50, 'Riley', 'DeleteBlocked', NULL, 0, NOW()),
        (51, 'Jamie', 'DeleteAllowed', 12, 3, NOW())");
    $db->exec("INSERT INTO deposit_dep (dep_ID, dep_Date, dep_Comment, dep_EnteredBy, dep_Closed, dep_Type) VALUES
        (100, '2025-03-01', 'March deposit', 1, 0, 'Bank')");
    $db->exec("INSERT INTO donationfund_fun (fun_ID, fun_Active, fun_Name, fun_Description) VALUES
        (2, 'true', 'Building', 'Building fund')");

    // Duplicate 21 has:
    //  1) family gift (plg_plgID=101, fam=10, per=21, dep=100)
    //  2) split gift group 'grp-split' (plg_plgID=102, 103, fam=10, per=21, dep=100)
    //  3) pledge with no family (plg_plgID=104, fam=NULL, per=21)
    //  4) payment with no family (plg_plgID=105, fam=NULL, per=21, dep=100)
    // Control rows (must remain untouched):
    //  5) family-only gift (plg_plgID=106, fam=10, per=NULL)
    //  6) winner's own gift (plg_plgID=107, fam=10, per=20)
    //  7) unrelated person's gift (plg_plgID=108, fam=10, per=22)
    $db->exec("INSERT INTO pledge_plg (plg_plgID, plg_FamID, plg_PerID, plg_FYID, plg_date, plg_amount, plg_method, plg_PledgeOrPayment, plg_fundID, plg_depID, plg_NonDeductible, plg_GroupKey, plg_DateLastEdited, plg_EditedBy) VALUES
        (101, 10, 21, 30, '2025-03-01', 120.00, 'CHECK', 'Payment', 1, 100, 0, 'grp-fam', '2025-03-02', 22),
        (102, 10, 21, 30, '2025-03-05', 60.00, 'CHECK', 'Payment', 1, 100, 0, 'grp-split', '2025-03-06', 22),
        (103, 10, 21, 30, '2025-03-05', 40.00, 'CHECK', 'Payment', 2, 100, 0, 'grp-split', '2025-03-06', 22),
        (104, NULL, 21, 30, '2025-01-10', 500.00, 'CASH', 'Pledge', 1, NULL, 0, 'grp-nofam-pledge', '2025-01-11', 22),
        (105, NULL, 21, 30, '2025-04-01', 75.00, 'CASH', 'Payment', 1, 100, 0, 'grp-nofam-pay', '2025-04-02', 22),
        (106, 10, NULL, 30, '2025-03-10', 50.00, 'CASH', 'Payment', 1, 100, 0, 'grp-fam-only', '2025-03-11', 22),
        (107, 10, 20, 30, '2025-03-12', 30.00, 'CASH', 'Payment', 1, 100, 0, 'grp-winner', '2025-03-13', 22),
        (108, 10, 22, 30, '2025-03-15', 25.00, 'CASH', 'Payment', 1, 100, 0, 'grp-other', '2025-03-16', 22)");

    $merge = new PersonMergeService();

    // Preview lists person-credited giving separately from finance actor changes.
    $plan = $merge->preview(PersonQuery::create()->findPk(20), PersonQuery::create()->findPk(21), 1);
    Assert::same([], $plan['blockers']);
    $movesByLabel = array_column($plan['moves'], 'count', 'label');
    Assert::same(5, $movesByLabel['Pledges and payments credited to this person'] ?? null);

    // Stale confirmation: adding a credited gift after preview invalidates the planHash and changes nothing.
    $db->exec("INSERT INTO pledge_plg (plg_plgID, plg_FamID, plg_PerID, plg_FYID, plg_date, plg_amount, plg_method, plg_PledgeOrPayment, plg_fundID, plg_depID, plg_NonDeductible, plg_GroupKey, plg_DateLastEdited, plg_EditedBy) VALUES
        (109, 10, 21, 30, '2025-04-10', 15.00, 'CASH', 'Payment', 1, 100, 0, 'grp-late', '2025-04-10', 22)");
    Assert::exception(
        static fn () => $merge->merge(20, 21, [], true, $plan['planHash'], 1),
        PersonMergeBlockedException::class,
        '%A%changed since the confirmation%A%'
    );
    Assert::true(PersonQuery::create()->filterById(21)->exists());
    Assert::same(6, PledgeQuery::create()->filterByPerId(21)->count());
    Assert::same(0, FinanceAuditQuery::create()->filterByAction(GivingAttributionService::ACTION_PERSON_MERGE)->count());

    // Remove the extra row and confirm with a fresh preview.
    $db->exec('DELETE FROM pledge_plg WHERE plg_plgID = 109');
    $freshPlan = $merge->preview(PersonQuery::create()->findPk(20), PersonQuery::create()->findPk(21), 1);
    $merge->merge(20, 21, [], true, $freshPlan['planHash'], 1);

    // Duplicate is gone; every original row still exists with the same ID, credited to winner 20, preserving family, amounts, edit metadata.
    Assert::false(PersonQuery::create()->filterById(21)->exists());
    $rows = $db->query('SELECT plg_plgID, plg_FamID, plg_PerID, plg_amount, plg_fundID, plg_date, plg_GroupKey, plg_depID, plg_DateLastEdited, plg_EditedBy FROM pledge_plg WHERE plg_plgID BETWEEN 101 AND 108 ORDER BY plg_plgID')->fetchAll(PDO::FETCH_ASSOC);
    $byId = [];
    foreach ($rows as $row) {
        $byId[(int) $row['plg_plgID']] = $row;
    }
    Assert::same(8, count($byId));
    foreach ([101 => 10, 102 => 10, 103 => 10, 104 => null, 105 => null] as $id => $expectedFam) {
        Assert::same(20, (int) $byId[$id]['plg_PerID'], "row $id credited to winner");
        Assert::same($expectedFam, $byId[$id]['plg_FamID'] === null ? null : (int) $byId[$id]['plg_FamID'], "row $id family preserved");
        Assert::same(22, (int) $byId[$id]['plg_EditedBy'], "row $id EditedBy preserved");
    }
    Assert::same('2025-03-02', $byId[101]['plg_DateLastEdited']);
    Assert::same('2025-03-06', $byId[102]['plg_DateLastEdited']);
    Assert::same('2025-01-11', $byId[104]['plg_DateLastEdited']);
    Assert::same('2025-04-02', $byId[105]['plg_DateLastEdited']);
    Assert::same(100, (int) $byId[105]['plg_depID']);

    // Control rows are untouched.
    Assert::null($byId[106]['plg_PerID']);
    Assert::same(10, (int) $byId[106]['plg_FamID']);
    Assert::same(20, (int) $byId[107]['plg_PerID']);
    Assert::same(22, (int) $byId[108]['plg_PerID']);

    // Winner's individual giving statement includes the transferred payments (101, 102, 103, 105) plus winner's own (107).
    $criteria = GivingStatementService::criteriaFromQuery([
        'DateStart' => '2025-01-01',
        'DateEnd' => '2025-12-31',
        'personId' => '20',
    ]);
    $statements = GivingStatementService::paymentsByStatement($criteria, GivingStatementService::MODE_INDIVIDUAL);
    Assert::true(isset($statements['person-20']));
    $statementIds = array_map(static fn ($p): int => (int) $p->getId(), $statements['person-20']);
    sort($statementIds);
    Assert::same([101, 102, 103, 105, 107], $statementIds);

    // Finance audit: exactly 1 attribution.person-merge entry per moved group (4 groups), 0 attribution.person-deleted entries.
    $auditEntries = FinanceAuditQuery::create()
        ->filterByAction(GivingAttributionService::ACTION_PERSON_MERGE)
        ->orderById()
        ->find();
    Assert::same(4, $auditEntries->count());
    Assert::same(0, FinanceAuditQuery::create()->filterByAction(GivingAttributionService::ACTION_PERSON_DELETED)->count());
    $auditedGroups = [];
    foreach ($auditEntries as $entry) {
        Assert::same(1, (int) $entry->getActorPerId());
        Assert::same(FinanceAuditService::ENTITY_PLEDGE_GROUP, $entry->getEntityType());
        $before = json_decode((string) $entry->getBefore(), true, 512, JSON_THROW_ON_ERROR);
        $after = json_decode((string) $entry->getAfter(), true, 512, JSON_THROW_ON_ERROR);
        Assert::same(count($before), count($after));
        foreach ($before as $i => $rowBefore) {
            Assert::same(21, $rowBefore['personId']);
            Assert::same(20, $after[$i]['personId']);
            Assert::same($rowBefore['familyId'], $after[$i]['familyId']);
        }
        $auditedGroups[$entry->getEntityId()] = count($before);
    }
    Assert::same(['grp-fam' => 1, 'grp-nofam-pay' => 1, 'grp-nofam-pledge' => 1, 'grp-split' => 2], array_replace(['grp-fam' => 0, 'grp-nofam-pay' => 0, 'grp-nofam-pledge' => 0, 'grp-split' => 0], $auditedGroups));

    // Audit events on winner record the moved count without exposing monetary amounts.
    $mergeNote = TimelineEventQuery::create()->filterByPerId(20)->filterByType(PersonMergeService::NOTE_TYPE)->filterByRestricted(false)->findOne();
    Assert::notNull($mergeNote);
    Assert::notContains('Pledges and payments credited to this person', (string) $mergeNote->getText());
    $privateNote = TimelineEventQuery::create()->filterByPerId(20)->filterByType(PersonMergeService::NOTE_TYPE)->filterByRestricted(true)->findOne();
    Assert::notNull($privateNote);
    Assert::contains('Pledges and payments credited to this person: 5', (string) $privateNote->getText());
    Assert::notContains('120.00', (string) $mergeNote->getText());
    Assert::notContains('500.00', (string) $mergeNote->getText());

    // Forced failure after giving move rolls back records, giving, finance audit entries and merge notes.
    $db->exec("INSERT INTO pledge_plg (plg_plgID, plg_FamID, plg_PerID, plg_FYID, plg_date, plg_amount, plg_method, plg_PledgeOrPayment, plg_fundID, plg_NonDeductible, plg_GroupKey, plg_DateLastEdited, plg_EditedBy) VALUES
        (201, 11, 31, 30, '2025-05-01', 80.00, 'CASH', 'Payment', 1, 0, 'grp-rollback', '2025-05-01', 1)");
    $rbPlan = $merge->preview(PersonQuery::create()->findPk(30), PersonQuery::create()->findPk(31), 1);
    $db->exec("CREATE TRIGGER fail_person_31_delete BEFORE DELETE ON person_per FOR EACH ROW
        BEGIN IF OLD.per_ID = 31 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced person merge failure'; END IF; END");
    try {
        $thrown = Assert::exception(
            static fn () => $merge->merge(30, 31, [], true, $rbPlan['planHash'], 1),
            Throwable::class
        );
        Assert::contains('forced person merge failure', (string) $thrown->getPrevious()?->getMessage());
    } finally {
        $db->exec('DROP TRIGGER IF EXISTS fail_person_31_delete');
    }
    Assert::true(PersonQuery::create()->filterById(31)->exists());
    Assert::same(31, (int) PledgeQuery::create()->findPk(201)->getPerId());
    Assert::same(0, FinanceAuditQuery::create()->filterByEntityId('grp-rollback')->count());
    Assert::same(0, TimelineEventQuery::create()->filterByPerId(30)->filterByType(PersonMergeService::NOTE_TYPE)->count());

    // Ordinary person deletion outside a merge retains existing behavior:
    // 1) Payment with no family blocks deletion.
    $db->exec("INSERT INTO pledge_plg (plg_plgID, plg_FamID, plg_PerID, plg_FYID, plg_date, plg_amount, plg_method, plg_PledgeOrPayment, plg_fundID, plg_NonDeductible, plg_GroupKey, plg_DateLastEdited, plg_EditedBy) VALUES
        (301, NULL, 50, 30, '2025-05-01', 45.00, 'CASH', 'Payment', 1, 0, 'grp-del-block', '2025-05-01', 1)");
    Assert::exception(
        static fn () => PersonQuery::create()->findPk(50)->delete(),
        PersonDeletionBlockedException::class,
        '%A%no family%A%'
    );
    Assert::true(PersonQuery::create()->filterById(50)->exists());

    // 2) Family gift has plg_PerID cleared and no-family pledge is deleted, with attribution.person-deleted audit entries.
    $db->exec("INSERT INTO pledge_plg (plg_plgID, plg_FamID, plg_PerID, plg_FYID, plg_date, plg_amount, plg_method, plg_PledgeOrPayment, plg_fundID, plg_NonDeductible, plg_GroupKey, plg_DateLastEdited, plg_EditedBy) VALUES
        (302, 12, 51, 30, '2025-05-02', 55.00, 'CASH', 'Payment', 1, 0, 'grp-del-fam', '2025-05-02', 1),
        (303, NULL, 51, 30, '2025-05-02', 90.00, 'CASH', 'Pledge', 1, 0, 'grp-del-pledge', '2025-05-02', 1)");
    PersonQuery::create()->findPk(51)->delete();
    Assert::false(PersonQuery::create()->filterById(51)->exists());
    Assert::null(PledgeQuery::create()->findPk(302)->getPerId());
    Assert::null(PledgeQuery::create()->findPk(303));
    Assert::same(2, FinanceAuditQuery::create()->filterByAction(GivingAttributionService::ACTION_PERSON_DELETED)->count());
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
