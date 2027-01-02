<?php

declare(strict_types=1);

use ChurchCRM\Authentication\AuthenticationProviders\IAuthenticationProvider;
use ChurchCRM\Authentication\AuthenticationResult;
use ChurchCRM\Authentication\Requests\AuthenticationRequest;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Exceptions\FamilyMergeBlockedException;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceipt;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceiptEventQuery;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceiptQuery;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceiptSourceQuery;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\FinanceAuditQuery;
use ChurchCRM\model\ChurchCRM\NoteQuery;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Service\CanadianDonationReceiptService;
use ChurchCRM\Service\CanadianGiftReviewService;
use ChurchCRM\Service\FamilyMergeService;
use ChurchCRM\Service\FinanceAuditService;
use ChurchCRM\Service\GivingAttributionService;
use ChurchCRM\Service\GivingStatementService;
use ChurchCRM\Service\TaxSignatureService;
use ChurchCRM\Slim\Middleware\Request\Auth\AdminAppRoleAuthMiddleware;
use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'family_merge_giving_receipts_test_' . bin2hex(random_bytes(6));
$archive = sys_get_temp_dir() . '/churchcrm-family-merge-receipts-' . bin2hex(random_bytes(6));

$removeDir = static function (string $dir) use (&$removeDir): void {
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir . '/' . $entry;
        if (is_dir($path)) {
            $removeDir($path);
        } else {
            @chmod($path, 0600);
            @unlink($path);
        }
    }
    @rmdir($dir);
};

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

    // Configure Canadian receipt archive & tax signature.
    mkdir($archive, 0700);
    foreach ([
        'sCanadianReceiptArchivePath' => $archive,
        'sChurchCountry' => 'CA',
        'sCharityLegalName' => 'Sample Canadian Charity',
        'sCharityRegisteredAddress' => "456 Sample Street\nOttawa ON K1A 0A1",
        'sCharityRegistrationNumber' => '123456789RR0001',
        'sReceiptIssueLocality' => 'Ottawa',
        'sTaxSigner' => 'Authorized Treasurer',
        'sCurrencySymbol' => '$',
        'sTaxSignatureStoragePath' => $archive . '-signature',
    ] as $setting => $value) {
        SystemConfig::setValue($setting, $value);
    }
    TaxSignatureService::setImageFromBase64('data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAHgAAAAoCAIAAAC6iKlyAAAAUklEQVR42u3QQQ0AAAgEoOtjJhsZ2hbOBxsJSPVwIApEi0a0aNEWRItGtGjRFkSLRrRo0YgWjWjRohEtGtGiRSNaNKJFi0a0aESLFo1o0Yj+ZwGy/zgts+HrHQAAAABJRU5ErkJggg==');
    CanadianDonationReceiptService::reconcileYear(2023, '');
    CanadianDonationReceiptService::reconcileYear(2024, '');

    $key = static fn (string $name): string => substr(hash('sha256', $name), 0, 32);

    // Families:
    //  10 (winner) + 11 (duplicate): Part 2 (giving audit) & Part 3 (issued, prepared, imported, cancelled receipts + replace)
    //  20 (winner) + 21 (duplicate): Part 2 empty-giving merge
    //  30 (winner) + 31 (duplicate): Part 3 dual active annual receipts for the same year (2024)
    //  40 (winner) + 41 (duplicate): Forced failure rollback test
    //  50 (unrelated control family)
    $db->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_Address1, fam_City, fam_State, fam_Zip, fam_Country, fam_DateEntered, fam_Envelope) VALUES
        (10, 'Martin', '10 Main St', 'Ottawa', 'ON', 'K1A 0A1', 'Canada', NOW(), 101),
        (11, 'Martin Dup', '11 Main St', 'Ottawa', 'ON', 'K1A 0A1', 'Canada', NOW(), 102),
        (20, 'EmptyWin', '20 Main St', 'Ottawa', 'ON', 'K1A 0A1', 'Canada', NOW(), 0),
        (21, 'EmptyDup', '21 Main St', 'Ottawa', 'ON', 'K1A 0A1', 'Canada', NOW(), 0),
        (30, 'DualWin', '30 Main St', 'Ottawa', 'ON', 'K1A 0A1', 'Canada', NOW(), 301),
        (31, 'DualDup', '31 Main St', 'Ottawa', 'ON', 'K1A 0A1', 'Canada', NOW(), 302),
        (40, 'RollWin', '40 Main St', 'Ottawa', 'ON', 'K1A 0A1', 'Canada', NOW(), 401),
        (41, 'RollDup', '41 Main St', 'Ottawa', 'ON', 'K1A 0A1', 'Canada', NOW(), 402),
        (50, 'Unrelated', '50 Main St', 'Ottawa', 'ON', 'K1A 0A1', 'Canada', NOW(), 501)");
    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_fam_ID, per_fmr_ID, per_DateEntered) VALUES
        (101, 'Alex', 'Martin', 10, 1, NOW()),
        (111, 'Sam', 'Martin', 11, 1, NOW()),
        (301, 'Pat', 'DualWin', 30, 1, NOW()),
        (311, 'Lee', 'DualDup', 31, 1, NOW()),
        (401, 'Kim', 'RollWin', 40, 1, NOW()),
        (411, 'Val', 'RollDup', 41, 1, NOW()),
        (501, 'Chris', 'Unrelated', 50, 1, NOW()),
        (600, 'NonAdmin', 'Finance', NULL, 0, NOW())");
    $db->exec("INSERT INTO donationfund_fun (fun_ID, fun_Active, fun_Name, fun_Description) VALUES
        (2, 'true', 'Missions', 'Missions fund')");

    // Part 2 + Part 3 giving for family 11 (multiple pledge groups, pledges & payments across years, family-level & person-credited):
    $db->exec("INSERT INTO pledge_plg (plg_plgID, plg_FamID, plg_PerID, plg_FYID, plg_date, plg_amount, plg_method, plg_PledgeOrPayment, plg_fundID, plg_NonDeductible, plg_GroupKey, plg_DateLastEdited, plg_EditedBy) VALUES
        (1001, 11, NULL, 28, '2023-06-01', 100.00, 'CASH', 'Payment', 1, 0, 'fam11-2023-pay', '2023-06-02', 501),
        (1002, 11, 111, 29, '2024-02-01', 75.00, 'CHECK', 'Payment', 1, 0, 'fam11-2024-split', '2024-02-02', 501),
        (1003, 11, 111, 29, '2024-02-01', 25.00, 'CHECK', 'Payment', 2, 0, 'fam11-2024-split', '2024-02-02', 501),
        (1004, 11, 111, 29, '2024-01-15', 600.00, 'CASH', 'Pledge', 1, 0, 'fam11-2024-pledge', '2024-01-16', 501),
        (1005, 50, 501, 28, '2023-07-01', 50.00, 'CASH', 'Payment', 1, 0, 'fam50-2023-pay', '2023-07-02', 501)");

    $answers = static function (int $familyId, int $year, string $donor): array {
        $payments = CanadianGiftReviewService::payments($familyId, $year);
        $review = CanadianGiftReviewService::reviewed($familyId, $year, $payments);
        if ($payments !== [] && $review['problems'] !== []) {
            $groups = [];
            $details = [];
            $anchors = [];
            foreach ($payments as $payment) {
                $id = (int) $payment->getId();
                $anchor = $anchors[$payment->getGroupKey()] ??= $id;
                $groups[$id] = $anchor;
                $details[$anchor] = ['state' => 'none'];
            }
            CanadianGiftReviewService::save($familyId, $year, $review['token'], $groups, $details);
        }

        return [

            'template' => 'canadian',
            'calendarYear' => (string) $year,
            'family' => [(string) $familyId],
            'donorNames' => [$familyId => $donor],
            'donorVerified' => [$familyId => '1'],
            'mixedDonors' => [$familyId => 'no'],
            'signerAuthorized' => '1',
            'monetaryOnly' => '1',
            'receivedDatesVerified' => '1',
            'snapshot' => [$familyId => GivingStatementService::canadianReview(['year' => $year, 'familyIds' => [$familyId]])[0]['snapshot']],
        ];
    };

    // Issue a real 2023 annual receipt for duplicate family 11 (covering payment 1001) and for unrelated family 50 (covering 1005).
    $issued11 = CanadianDonationReceiptService::issue($answers(11, 2023, 'Sam Martin'), $key('issue-11-2023'))[0];
    Assert::true($issued11['ok']);
    $issued50 = CanadianDonationReceiptService::issue($answers(50, 2023, 'Chris Unrelated'), $key('issue-50-2023'))[0];
    Assert::true($issued50['ok']);

    // Also add an imported individual receipt (2024, covering 1002), a cancelled receipt (2022), and a prepared receipt (2021) on family 11.
    $pdfBytes = "%PDF-1.4\nimported-fixture\n%%EOF";
    $imported11 = CanadianDonationReceiptService::import([
        'serial' => '2024-IMP-11', 'year' => '2024', 'familyId' => '11', 'kind' => 'individual',
        'donorName' => 'Sam Martin Original', 'issueDate' => '2024-03-01', 'evidence' => 'Office binder', 'state' => 'active',
    ], [1002], $pdfBytes, $key('import-11-2024'));
    $cancelled11 = CanadianDonationReceiptService::import([
        'serial' => '2022-CAN-11', 'year' => '2022', 'familyId' => '11', 'kind' => 'annual',
        'donorName' => 'Sam Martin Cancelled', 'issueDate' => '2022-12-31', 'evidence' => 'Office binder',
        'state' => 'cancelled', 'cancelReason' => 'Spoiled',
    ], [], null, $key('import-11-2022-cancelled'));
    $db->exec("INSERT INTO canadian_receipt_cdr
        (cdr_Serial, cdr_FamID, cdr_Year, cdr_Kind, cdr_Origin, cdr_State, cdr_ActiveAnnualKey, cdr_DonorName, cdr_Snapshot, cdr_GrossCents, cdr_EligibleCents, cdr_IssueDate, cdr_TemplateVersion, cdr_PreparedBy, cdr_PreparedAt)
        VALUES ('2021-PREP-11', 11, 2021, 'annual', 'register', 'prepared', '11:2021', 'Sam Martin Prep', '{\"year\":2021}', 4000, 4000, '2022-01-10', 'ca-receipt-2', 1, NOW())");
    $prepared11 = CanadianDonationReceiptQuery::create()->filterBySerial('2021-PREP-11')->findOne();
    Assert::notNull($prepared11);

    // Snapshot immutable fields of all 4 receipts before merge.
    $beforeReceipts = [];
    foreach ([$issued11['receiptId'], $imported11->getId(), $cancelled11->getId(), $prepared11->getId()] as $rid) {
        $r = CanadianDonationReceiptQuery::create()->findPk($rid);
        $beforeReceipts[$rid] = [
            'serial' => $r->getSerial(),
            'state' => $r->getState(),
            'donorName' => $r->getDonorName(),
            'snapshot' => $r->getSnapshot(),
            'grossCents' => $r->getGrossCents(),
            'eligibleCents' => $r->getEligibleCents(),
            'pdfRef' => $r->getPdfRef(),
            'pdfSha256' => $r->getPdfSha256(),
            'replacesId' => $r->getReplacesId(),
        ];
    }
    $beforeSources11 = CanadianDonationReceiptSourceQuery::create()->filterByReceiptId($issued11['receiptId'])->find()->toArray();

    $merge = new FamilyMergeService();

    // Preview shows Canadian donation receipts count (4) and Pledges and payments count (4).
    $plan10 = $merge->preview(FamilyQuery::create()->findPk(10), FamilyQuery::create()->findPk(11));
    Assert::same([], $plan10['blockers']);
    $moves10 = array_column($plan10['moves'], 'count', 'label');
    Assert::same(4, $moves10['Pledges and payments'] ?? null);
    Assert::same(4, $moves10['Canadian donation receipts'] ?? null);

    // Stale confirmation: adding a receipt after preview causes confirmation to fail and changes nothing.
    $extraReceipt = CanadianDonationReceiptService::import([
        'serial' => '2020-STALE-11', 'year' => '2020', 'familyId' => '11', 'kind' => 'annual',
        'donorName' => 'Sam Martin Stale', 'issueDate' => '2020-12-31', 'evidence' => 'Office binder',
        'state' => 'cancelled', 'cancelReason' => 'Test',
    ], [], null, $key('import-11-stale'));
    Assert::exception(
        static fn () => $merge->merge(10, 11, [], $plan10['planHash'], 1),
        FamilyMergeBlockedException::class,
        '%A%changed since the confirmation%A%'
    );
    Assert::true(FamilyQuery::create()->filterById(11)->exists());
    Assert::same(11, (int) CanadianDonationReceiptQuery::create()->findPk($issued11['receiptId'])->getFamId());
    Assert::same(0, FinanceAuditQuery::create()->filterByAction(GivingAttributionService::ACTION_FAMILY_MERGE)->count());

    // Merge with fresh preview (now 5 receipts on family 11).
    $freshPlan10 = $merge->preview(FamilyQuery::create()->findPk(10), FamilyQuery::create()->findPk(11));
    Assert::same(5, array_column($freshPlan10['moves'], 'count', 'label')['Canadian donation receipts'] ?? null);
    $merge->merge(10, 11, [], $freshPlan10['planHash'], 1);

    // Family 11 is deleted; all giving moved to family 10 retaining person credit, EditedBy, DateLastEdited.
    Assert::false(FamilyQuery::create()->filterById(11)->exists());
    foreach ([1001 => null, 1002 => 111, 1003 => 111, 1004 => 111] as $plgId => $expectedPer) {
        $p = PledgeQuery::create()->findPk($plgId);
        Assert::same(10, (int) $p->getFamId());
        Assert::same($expectedPer, $p->getPerId() === null ? null : (int) $p->getPerId());
        Assert::same(501, (int) $p->getEditedBy());
    }
    Assert::same('2023-06-02', PledgeQuery::create()->findPk(1001)->getDateLastEdited('Y-m-d'));
    Assert::same('2024-02-02', PledgeQuery::create()->findPk(1002)->getDateLastEdited('Y-m-d'));
    Assert::same('2024-01-16', PledgeQuery::create()->findPk(1004)->getDateLastEdited('Y-m-d'));

    // Part 2 audit: exactly 1 attribution.family-merge entry per moved group (3 groups), actor=1, before fam=11, after fam=10.
    $famAudit = FinanceAuditQuery::create()->filterByAction(GivingAttributionService::ACTION_FAMILY_MERGE)->orderById()->find();
    Assert::same(3, $famAudit->count());
    foreach ($famAudit as $entry) {
        Assert::same(1, (int) $entry->getActorPerId());
        Assert::same(FinanceAuditService::ENTITY_PLEDGE_GROUP, $entry->getEntityType());
        $before = json_decode((string) $entry->getBefore(), true, 512, JSON_THROW_ON_ERROR);
        $after = json_decode((string) $entry->getAfter(), true, 512, JSON_THROW_ON_ERROR);
        foreach ($before as $i => $rowBefore) {
            Assert::same(11, $rowBefore['familyId']);
            Assert::same(10, $after[$i]['familyId']);
            Assert::same($rowBefore['personId'], $after[$i]['personId']);
        }
    }

    // Part 3 receipts: all 5 receipts now point to winner 10; immutable fields unchanged; ActiveAnnualKey updated.
    Assert::same(5, CanadianDonationReceiptQuery::create()->filterByFamId(10)->count());
    foreach ($beforeReceipts as $rid => $expected) {
        $r = CanadianDonationReceiptQuery::create()->findPk($rid);
        Assert::same(10, (int) $r->getFamId());
        Assert::same($expected['serial'], $r->getSerial());
        Assert::same($expected['state'], $r->getState());
        Assert::same($expected['donorName'], $r->getDonorName());
        Assert::same($expected['snapshot'], $r->getSnapshot());
        Assert::same($expected['grossCents'], $r->getGrossCents());
        Assert::same($expected['eligibleCents'], $r->getEligibleCents());
        Assert::same($expected['pdfRef'], $r->getPdfRef());
        Assert::same($expected['pdfSha256'], $r->getPdfSha256());
        Assert::same($expected['replacesId'], $r->getReplacesId());
    }
    Assert::same('10:2023', CanadianDonationReceiptQuery::create()->findPk($issued11['receiptId'])->getActiveAnnualKey());
    Assert::same('10:2021', CanadianDonationReceiptQuery::create()->findPk($prepared11->getId())->getActiveAnnualKey());
    Assert::null(CanadianDonationReceiptQuery::create()->findPk($imported11->getId())->getActiveAnnualKey());
    Assert::null(CanadianDonationReceiptQuery::create()->findPk($cancelled11->getId())->getActiveAnnualKey());
    Assert::same($beforeSources11, CanadianDonationReceiptSourceQuery::create()->filterByReceiptId($issued11['receiptId'])->find()->toArray());

    // Unrelated family 50's receipt is untouched.
    $r50 = CanadianDonationReceiptQuery::create()->findPk($issued50['receiptId']);
    Assert::same(50, (int) $r50->getFamId());
    Assert::same('50:2023', $r50->getActiveAnnualKey());

    // Receipt event logged with actor, both family IDs, moved receipt IDs, and family-merge event text.
    $mergeEvent = CanadianDonationReceiptEventQuery::create()->filterByAction('family_merge')->findOne();
    Assert::notNull($mergeEvent);
    Assert::same(1, (int) $mergeEvent->getActorPerId());
    $eventData = json_decode((string) $mergeEvent->getDetail(), true, 512, JSON_THROW_ON_ERROR);
    Assert::same(11, $eventData['from']);
    Assert::same(10, $eventData['to']);
    Assert::same(5, count($eventData['receiptIds']));
    $eventText = CanadianDonationReceiptService::eventText($mergeEvent);
    Assert::contains('Family #11 was merged into family #10', $eventText);
    Assert::contains('5 receipts moved', $eventText);

    // Notes: moved serials and receipt count are in the PRIVATE note only, never the public note.
    $publicNote = NoteQuery::create()->filterByFamId(10)->filterByType(FamilyMergeService::NOTE_TYPE)->filterByPrivate(0)->findOne();
    $privateNote = NoteQuery::create()->filterByFamId(10)->filterByType(FamilyMergeService::NOTE_TYPE)->filterByPrivate(1)->findOne();
    Assert::notNull($publicNote);
    Assert::notNull($privateNote);
    Assert::notContains('Canadian donation receipts', (string) $publicNote->getText());
    Assert::notContains($issued11['serial'], (string) $publicNote->getText());
    Assert::notContains('2024-IMP-11', (string) $publicNote->getText());
    Assert::contains('Canadian donation receipts: 5', (string) $privateNote->getText());
    Assert::contains($issued11['serial'], (string) $privateNote->getText());
    Assert::contains('2024-IMP-11', (string) $privateNote->getText());

    // Issuing another annual receipt for transferred year 2023 reports the existing receipt.
    $conflicts2023 = CanadianDonationReceiptService::conflicts(10, 2023, [PledgeQuery::create()->findPk(1001)]);
    Assert::notSame([], $conflicts2023);
    Assert::contains($issued11['serial'], implode(' ', $conflicts2023));

    // Replacing the active transferred 2023 annual receipt works for winner 10!
    $replaceInput = $answers(10, 2023, 'Alex Martin') + ['reason' => 'Updated donor name after household merge'];
    $replaced = CanadianDonationReceiptService::replace($issued11['receiptId'], $replaceInput, $key('replace-10-2023'));
    Assert::true($replaced['ok']);
    Assert::same(CanadianDonationReceipt::STATE_CANCELLED, CanadianDonationReceiptQuery::create()->findPk($issued11['receiptId'])->getState());
    $replacementRow = CanadianDonationReceiptQuery::create()->findPk($replaced['receiptId']);
    Assert::same(10, (int) $replacementRow->getFamId());
    Assert::same('10:2023', $replacementRow->getActiveAnnualKey());
    Assert::same($issued11['receiptId'], $replacementRow->getReplacesId());

    // Part 2: Merging a duplicate family with NO giving succeeds and writes no attribution audit entries.
    $auditCountBeforeEmpty = FinanceAuditQuery::create()->filterByAction(GivingAttributionService::ACTION_FAMILY_MERGE)->count();
    $plan20 = $merge->preview(FamilyQuery::create()->findPk(20), FamilyQuery::create()->findPk(21));
    $merge->merge(20, 21, [], $plan20['planHash'], 1);
    Assert::false(FamilyQuery::create()->filterById(21)->exists());
    Assert::same($auditCountBeforeEmpty, FinanceAuditQuery::create()->filterByAction(GivingAttributionService::ACTION_FAMILY_MERGE)->count());

    // Part 3: Dual active annual receipts for the same year (2024) on families 30 and 31.
    $db->exec("INSERT INTO pledge_plg (plg_plgID, plg_FamID, plg_PerID, plg_FYID, plg_date, plg_amount, plg_method, plg_PledgeOrPayment, plg_fundID, plg_NonDeductible, plg_GroupKey, plg_DateLastEdited, plg_EditedBy) VALUES
        (3001, 30, 301, 29, '2024-05-01', 110.00, 'CASH', 'Payment', 1, 0, 'fam30-2024', '2024-05-01', 1),
        (3002, 31, 311, 29, '2024-06-01', 90.00, 'CASH', 'Payment', 1, 0, 'fam31-2024', '2024-06-01', 1)");
    $dual30 = CanadianDonationReceiptService::issue($answers(30, 2024, 'Pat DualWin'), $key('dual-30-2024'))[0];
    $dual31 = CanadianDonationReceiptService::issue($answers(31, 2024, 'Lee DualDup'), $key('dual-31-2024'))[0];
    Assert::true($dual30['ok']);
    Assert::true($dual31['ok']);

    $plan30 = $merge->preview(FamilyQuery::create()->findPk(30), FamilyQuery::create()->findPk(31));
    $merge->merge(30, 31, [], $plan30['planHash'], 1);
    Assert::false(FamilyQuery::create()->filterById(31)->exists());

    // Both receipts remain active on winner 30 without unique-key conflict.
    $r30 = CanadianDonationReceiptQuery::create()->findPk($dual30['receiptId']);
    $r31 = CanadianDonationReceiptQuery::create()->findPk($dual31['receiptId']);
    Assert::same(30, (int) $r30->getFamId());
    Assert::same(30, (int) $r31->getFamId());
    Assert::same(CanadianDonationReceipt::STATE_ISSUED, $r30->getState());
    Assert::same(CanadianDonationReceipt::STATE_ISSUED, $r31->getState());
    Assert::same('30:2024', $r30->getActiveAnnualKey());
    Assert::null($r31->getActiveAnnualKey());

    // New annual receipt for 2024 is refused; covered payments cannot be receipted again.
    Assert::notSame([], CanadianDonationReceiptService::conflicts(30, 2024, [PledgeQuery::create()->findPk(3001), PledgeQuery::create()->findPk(3002)]));
    Assert::exception(
        static fn () => CanadianDonationReceiptService::import([
            'serial' => '2024-DUP-PAY', 'year' => '2024', 'familyId' => '30', 'kind' => 'individual',
            'donorName' => 'Pat DualWin', 'issueDate' => '2024-12-31', 'evidence' => 'Dup', 'state' => 'active',
        ], [3002], null, $key('dup-pay-3002')),
        InvalidArgumentException::class,
        '%A%already on an active receipt%A%'
    );

    // Cancel the receipt that held ActiveAnnualKey (r30); the other receipt (r31, ActiveAnnualKey=NULL) STILL prevents issuing a new annual receipt!
    CanadianDonationReceiptService::cancel($r30->getId(), 'Consolidating duplicate annual receipt', $key('cancel-r30'));
    Assert::same(CanadianDonationReceipt::STATE_ISSUED, CanadianDonationReceiptQuery::create()->findPk($r31->getId())->getState());
    $conflictsAfterCancel = CanadianDonationReceiptService::conflicts(30, 2024, [PledgeQuery::create()->findPk(3001)]);
    Assert::notSame([], $conflictsAfterCancel);
    Assert::contains($r31->getSerial(), implode(' ', $conflictsAfterCancel));
    Assert::same($r31->getSerial(), CanadianDonationReceiptService::issuedAnnualReceipts([30], 2024)[30]['serial'] ?? null);
    Assert::exception(
        static fn () => CanadianDonationReceiptService::import([
            'serial' => '2024-IMP-ANNUAL-30', 'year' => '2024', 'familyId' => '30', 'kind' => 'annual',
            'donorName' => 'Pat DualWin', 'issueDate' => '2024-12-31', 'evidence' => 'Dup', 'state' => 'active',
        ], [], null, $key('dup-annual-30')),
        InvalidArgumentException::class,
        '%A%already on an active receipt%A%'
    );

    // Forced failure after giving & receipt moves rolls back family, giving, receipts, finance audit, receipt events, and merge notes.
    $db->exec("INSERT INTO pledge_plg (plg_plgID, plg_FamID, plg_PerID, plg_FYID, plg_date, plg_amount, plg_method, plg_PledgeOrPayment, plg_fundID, plg_NonDeductible, plg_GroupKey, plg_DateLastEdited, plg_EditedBy) VALUES
        (4001, 41, 411, 29, '2024-07-01', 65.00, 'CASH', 'Payment', 1, 0, 'fam41-rollback', '2024-07-01', 1)");
    $rbReceipt = CanadianDonationReceiptService::issue($answers(41, 2024, 'Val RollDup'), $key('rb-41-2024'))[0];
    Assert::true($rbReceipt['ok']);
    $rbPlan = $merge->preview(FamilyQuery::create()->findPk(40), FamilyQuery::create()->findPk(41));
    $eventsBeforeRb = CanadianDonationReceiptEventQuery::create()->filterByAction('family_merge')->count();
    $db->exec("CREATE TRIGGER fail_family_41_delete BEFORE DELETE ON family_fam FOR EACH ROW
        BEGIN IF OLD.fam_ID = 41 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced family merge failure'; END IF; END");
    try {
        $thrown = Assert::exception(
            static fn () => $merge->merge(40, 41, [], $rbPlan['planHash'], 1),
            Throwable::class
        );
        Assert::contains('forced family merge failure', (string) $thrown->getPrevious()?->getMessage());
    } finally {
        $db->exec('DROP TRIGGER IF EXISTS fail_family_41_delete');
    }
    Assert::true(FamilyQuery::create()->filterById(41)->exists());
    Assert::same(41, (int) PledgeQuery::create()->findPk(4001)->getFamId());
    Assert::same(41, (int) CanadianDonationReceiptQuery::create()->findPk($rbReceipt['receiptId'])->getFamId());
    Assert::same('41:2024', CanadianDonationReceiptQuery::create()->findPk($rbReceipt['receiptId'])->getActiveAnnualKey());
    Assert::same(0, FinanceAuditQuery::create()->filterByEntityId('fam41-rollback')->count());
    Assert::same($eventsBeforeRb, CanadianDonationReceiptEventQuery::create()->filterByAction('family_merge')->count());
    Assert::same(0, NoteQuery::create()->filterByFamId(40)->filterByType(FamilyMergeService::NOTE_TYPE)->count());

    // RBAC in BOTH modes: merges remain admin-only (admin passes, non-admin finance user is refused).
    $db->exec("UPDATE user_usr SET usr_Admin = 1 WHERE usr_per_ID = 1");
    $db->exec("INSERT INTO user_usr (usr_per_ID, usr_UserName, usr_Admin, usr_Finance) VALUES (600, 'finance_nonadmin', 0, 1)");
    $db->exec("INSERT IGNORE INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedAt) SELECT 1, rol_ID, NOW() FROM role_rol WHERE rol_Key = 'administrator'");
    $db->exec("INSERT IGNORE INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedAt) SELECT 600, rol_ID, NOW() FROM role_rol WHERE rol_Key = 'finance-manager'");
    $adminUser = UserQuery::create()->findPk(1);
    $nonAdminUser = UserQuery::create()->findPk(600);
    Assert::notNull($adminUser);
    Assert::notNull($nonAdminUser);

    $setAuthUser = static function (User $u): void {
        $_SESSION['AuthenticationProvider'] = new class ($u) implements IAuthenticationProvider {
            public function __construct(private readonly User $user)
            {
            }

            public function authenticate(AuthenticationRequest $request): AuthenticationResult
            {
                return new AuthenticationResult();
            }

            public function endSession(): void
            {
            }

            public function getCurrentUser(): User
            {
                return $this->user;
            }

            public function getPasswordChangeURL(): string
            {
                return '';
            }

            public function isActive(): bool
            {
                return true;
            }

            public function isLocal(): bool
            {
                return true;
            }

            public function validateUserSessionIsActive(bool $updateLastOperationTimestamp): AuthenticationResult
            {
                return new AuthenticationResult();
            }
        };
    };

    $handler = new class () implements \Psr\Http\Server\RequestHandlerInterface {
        public function handle(\Psr\Http\Message\ServerRequestInterface $request): \Psr\Http\Message\ResponseInterface
        {
            return (new Response())->withStatus(200);
        }
    };
    $factory = new ServerRequestFactory();
    foreach (['both', 'roles-only'] as $mode) {
        $db->exec("UPDATE config_cfg SET cfg_value = '$mode' WHERE cfg_name = 'sAuthorizationMode'");
        SystemConfig::init();
        foreach ([
            ['GET', '/admin/api/person-merge/preview'],
            ['POST', '/admin/api/person-merge'],
            ['GET', '/admin/api/family-merge/preview'],
            ['POST', '/admin/api/family-merge'],
        ] as [$method, $path]) {
            $req = $factory->createServerRequest($method, $path);
            $setAuthUser($adminUser);
            Assert::same(200, (new AdminAppRoleAuthMiddleware())->process($req, $handler)->getStatusCode(), "$mode admin $method $path");
            $setAuthUser($nonAdminUser);
            Assert::same(403, (new AdminAppRoleAuthMiddleware())->process($req, $handler)->getStatusCode(), "$mode non-admin $method $path");
        }
    }
} finally {
    $removeDir($archive);
    $removeDir($archive . '-signature');
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
