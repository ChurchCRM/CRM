<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceipt;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceiptEvent;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceiptEventQuery;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceiptQuery;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceiptSourceQuery;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Service\CanadianDonationReceiptService;
use ChurchCRM\Service\CanadianReceiptArchiveService;
use ChurchCRM\Service\CanadianGiftReviewService;
use ChurchCRM\Service\DemoCanadaService;
use ChurchCRM\Service\GivingStatementService;
use ChurchCRM\Service\TaxSignatureService;
use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'canadian_receipt_test_' . bin2hex(random_bytes(6));
$archive = sys_get_temp_dir() . '/churchcrm-receipt-archive-' . bin2hex(random_bytes(6));

try {
    $admin->exec("CREATE DATABASE `$schema`");
    $db = new PDO($dsn . ';dbname=' . $schema, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $db);
    $reviewTables = ['canadian_gift_source_cgs', 'canadian_gift_review_cgr'];
    $freshDdl = array_map(static fn (string $table): string => $db->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1], $reviewTables);
    foreach ($reviewTables as $table) {
        $db->exec("DROP TABLE `$table`");
    }
    for ($run = 0; $run < 2; ++$run) {
        SQLUtils::sqlImport(APP_ROOT . '/mysql/upgrade/7.10.0-canadian-gift-reviews.sql', $db);
    }
    Assert::same($freshDdl, array_map(static fn (string $table): string => $db->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1], $reviewTables));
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

    $db->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered, fam_Envelope) VALUES (10, 'Smith', NOW(), 42)");
    $db->exec("INSERT INTO pledge_plg (plg_plgID, plg_FamID, plg_FYID, plg_date, plg_amount, plg_method, plg_PledgeOrPayment, plg_fundID, plg_NonDeductible, plg_GroupKey)
        VALUES (1, 10, 29, '2024-02-01', 30.00, 'CASH', 'Payment', 1, 0, 'cash|1'), (2, 10, 29, '2024-03-01', 20.00, 'CASH', 'Payment', 1, 0, 'cash|2')");

    $import = static fn (string $serial, array $payments, string $key, ?string $pdf = null, string $kind = 'individual'): CanadianDonationReceipt => CanadianDonationReceiptService::import([
        'serial' => $serial, 'year' => '2024', 'familyId' => '10', 'kind' => $kind, 'donorName' => 'Ann Smith',
        'issueDate' => '2024-04-01', 'evidence' => 'Paper copy in the office binder', 'state' => 'active',
    ], $payments, $pdf, $key);
    $key = static fn (string $name): string => substr(hash('sha256', $name), 0, 32);
    $refused = static fn (callable $write, string $phrase) => Assert::true(str_contains(Assert::exception($write, InvalidArgumentException::class)->getMessage(), $phrase));

    // The register refuses issuance until the folder is private and the year is reconciled.
    Assert::false(CanadianReceiptArchiveService::isConfigured());
    SystemConfig::setValue('sCanadianReceiptArchivePath', APP_ROOT . '/tmp_attach');
    Assert::false(CanadianReceiptArchiveService::isConfigured());
    mkdir($archive, 0700);
    SystemConfig::setValue('sCanadianReceiptArchivePath', $archive);
    Assert::true(CanadianReceiptArchiveService::isConfigured());
    Assert::false(CanadianDonationReceiptService::isYearReconciled(2024));
    CanadianDonationReceiptService::reconcileYear(2024, 'No paper receipts');
    Assert::true(CanadianDonationReceiptService::isYearReconciled(2024));
    Assert::same([], CanadianDonationReceiptService::issuanceProblems(2024));

    // An imported receipt keeps its original byte for byte and refuses a damaged one.
    $pdf = "%PDF-1.4\nfixture\n%%EOF";
    $first = $import('2024-42', [1], $key('import-one'), $pdf);
    Assert::same($first->getId(), $import('2024-42', [1], $key('import-one'), $pdf)->getId());
    Assert::same($pdf, CanadianDonationReceiptService::original($first->getId())['bytes']);
    Assert::same(hash('sha256', $pdf), $first->getPdfSha256());
    Assert::same(0400, fileperms($archive . '/' . $first->getPdfRef()) & 0777);

    // One payment is on one active receipt; a serial is used once.
    $refused(fn () => $import('2024-42-02', [1], $key('import-two')), 'already on an active receipt');
    $refused(fn () => $import('2024-42', [2], $key('import-three')), 'already in the register');
    $second = $import('2024-42-02', [2], $key('import-four'), null, 'annual');
    $refused(fn () => $import('2024-42-03', [], $key('import-five'), null, 'annual'), 'already on an active receipt');
    $refused(fn () => $import('2024-42-09', [], $key('import-nine')), 'not recorded in ChurchCRM');

    // The retained row and its history cannot be rewritten or removed.
    Assert::exception(fn () => CanadianDonationReceiptQuery::create()->findPk($first->getId())->setDonorName('Someone else')->save(), Throwable::class);
    Assert::exception(fn () => CanadianDonationReceiptQuery::create()->findPk($first->getId())->delete(), Throwable::class);
    Assert::exception(fn () => CanadianDonationReceiptEventQuery::create()->findOne()->setDetail('edited')->save(), Throwable::class);
    Assert::exception(fn () => CanadianDonationReceiptEventQuery::create()->findOne()->delete(), Throwable::class);
    Assert::exception(fn () => CanadianDonationReceiptSourceQuery::create()->findOne()->delete(), Throwable::class);

    // Cancelling keeps the row and its number, and frees its payments.
    $refused(fn (): CanadianDonationReceipt => CanadianDonationReceiptService::cancel($second->getId(), ' ', $key('cancel-one')), 'reason');
    $cancelled = CanadianDonationReceiptService::cancel($second->getId(), 'Spoiled print', $key('cancel-one'));
    Assert::same(CanadianDonationReceipt::STATE_CANCELLED, $cancelled->getState());
    Assert::null($cancelled->getActiveAnnualKey());
    Assert::same([], CanadianDonationReceiptService::conflicts(10, 2024, [PledgeQuery::create()->findPk(2)]));
    Assert::notSame([], CanadianDonationReceiptService::conflicts(10, 2024, [PledgeQuery::create()->findPk(1)]));
    $refused(fn () => $import('2024-42-02', [2], $key('import-six')), 'already in the register');
    $import('2024-42-03', [2], $key('import-seven'), null, 'annual');
    Assert::same(3, CanadianDonationReceiptQuery::create()->count());

    // A damaged original is reported, never rebuilt.
    chmod($archive . '/' . $first->getPdfRef(), 0600);
    file_put_contents($archive . '/' . $first->getPdfRef(), $pdf . 'tampered');
    Assert::false(CanadianReceiptArchiveService::isIntact((string) $first->getPdfRef(), (string) $first->getPdfSha256()));
    Assert::exception(fn (): array => CanadianDonationReceiptService::original($first->getId()), RuntimeException::class);
    Assert::true(CanadianReceiptArchiveService::restore((string) $first->getPdfRef(), (string) $first->getPdfSha256(), $pdf));
    Assert::same($pdf, CanadianDonationReceiptService::original($first->getId())['bytes']);
    // Issuance: numbers skip every serial ever used, a failed store keeps its number cancelled, a retry repeats its result.
    foreach ([
        'sChurchCountry' => 'CA', 'sCharityLegalName' => 'Sample Canadian Charity', 'sCharityRegisteredAddress' => "456 Sample Street\nOttawa ON K1A 0A1",
        'sCharityRegistrationNumber' => '123456789RR0001', 'sReceiptIssueLocality' => 'Ottawa', 'sTaxSigner' => 'Authorized Treasurer',
        'sCurrencySymbol' => '$', 'sTaxSignatureStoragePath' => $archive . '-signature',
    ] as $setting => $value) {
        SystemConfig::setValue($setting, $value);
    }
    TaxSignatureService::setImageFromBase64('data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAHgAAAAoCAIAAAC6iKlyAAAAUklEQVR42u3QQQ0AAAgEoOtjJhsZ2hbOBxsJSPVwIApEi0a0aNEWRItGtGjRFkSLRrRo0YgWjWjRohEtGtGiRSNaNKJFi0a0aESLFo1o0Yj+ZwGy/zgts+HrHQAAAABJRU5ErkJggg==');
    $db->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_Address1, fam_City, fam_State, fam_Zip, fam_Country, fam_DateEntered, fam_Envelope)
        VALUES (30, 'Lee', '12 rue Exemple', 'Montréal', 'QC', 'H2X 1Y4', 'Canada', NOW(), 77)");
    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_fam_ID, per_fmr_ID, per_DateEntered) VALUES (301, 'Dana', 'Lee', 30, 1, NOW())");
    $db->exec("INSERT INTO pledge_plg (plg_plgID, plg_FamID, plg_FYID, plg_date, plg_amount, plg_method, plg_PledgeOrPayment, plg_fundID, plg_NonDeductible, plg_GroupKey)
        VALUES (3, 30, 28, '2023-06-01', 40.00, 'CASH', 'Payment', 1, 0, 'cash|3')");
    CanadianDonationReceiptService::reconcileYear(2023, '');
    CanadianDonationReceiptService::import(['serial' => '2023-77', 'year' => '2023', 'familyId' => '30', 'kind' => 'annual', 'donorName' => 'Dana Lee',
        'issueDate' => '2023-12-31', 'evidence' => 'Paper copy', 'state' => 'cancelled', 'cancelReason' => 'Spoiled'], [], null, $key('import-eight'));
    $saveReview = static function (int $familyId, array $groups, array $fields): void {
        $payments = CanadianGiftReviewService::payments($familyId, 2023);
        $review = CanadianGiftReviewService::reviewed($familyId, 2023, $payments);
        CanadianGiftReviewService::save($familyId, 2023, $review['token'], $groups, $fields);
    };
    $saveReview(30, [3 => 3], [3 => ['state' => 'none']]);
    $answers = static fn (int $familyId, string $donor): array => [
        'template' => 'canadian', 'calendarYear' => '2023', 'family' => [(string) $familyId], 'donorNames' => [$familyId => $donor], 'donorVerified' => [$familyId => '1'],
        'mixedDonors' => [$familyId => 'no'], 'signerAuthorized' => '1', 'monetaryOnly' => '1', 'receivedDatesVerified' => '1',
        'snapshot' => [$familyId => GivingStatementService::canadianReview(['year' => 2023, 'familyIds' => [$familyId]])[0]['snapshot']],
    ];
    $issue = static fn (string $name): array => CanadianDonationReceiptService::issue($answers(30, 'Dana Lee'), $key($name))[0];

    touch($archive . '/2023');
    $failed = $issue('issue-one');
    Assert::false($failed['ok']);
    Assert::same('2023-77-02', $failed['serial']);
    $failedRow = CanadianDonationReceiptQuery::create()->findPk($failed['receiptId']);
    Assert::same(CanadianDonationReceipt::STATE_CANCELLED, $failedRow->getState());
    Assert::contains('Preparation failed', (string) $failedRow->getCancelReason());
    Assert::same([], CanadianDonationReceiptService::conflicts(30, 2023, [PledgeQuery::create()->findPk(3)]));

    unlink($archive . '/2023');
    $issued = $issue('issue-two');
    Assert::true($issued['ok']);
    Assert::same('2023-77-03', $issued['serial']);
    Assert::same($issued['receiptId'], $issue('issue-two')['receiptId']);
    Assert::true($issue('issue-two')['repeated']);
    Assert::exception(fn () => $issue('issue-three'), InvalidArgumentException::class);
    $bytes = CanadianDonationReceiptService::original($issued['receiptId'])['bytes'];
    Assert::true(str_starts_with($bytes, '%PDF-'));

    // A covered gift moved to another household flags the receipt; the receipt stays as issued.
    $db->exec('UPDATE pledge_plg SET plg_FamID = 10 WHERE plg_plgID = 3');
    Assert::contains('now belongs to another family', implode(' ', CanadianDonationReceiptService::reviewFlags([CanadianDonationReceiptQuery::create()->findPk($issued['receiptId'])])[$issued['receiptId']] ?? []));
    $db->exec('UPDATE pledge_plg SET plg_FamID = 30 WHERE plg_plgID = 3');
    Assert::same([], CanadianDonationReceiptService::reviewFlags([CanadianDonationReceiptQuery::create()->findPk($issued['receiptId'])]));

    // Two requests finish the same prepared receipt: the one that commits first issues it,
    // the other sees the committed row under its lock, reports it as issued and leaves no file behind.
    $db->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_Address1, fam_City, fam_State, fam_Zip, fam_Country, fam_DateEntered, fam_Envelope)
        VALUES (40, 'Roy', '8 Sample Road', 'Ottawa', 'ON', 'K1A 0A1', 'Canada', NOW(), 88)");
    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_fam_ID, per_fmr_ID, per_DateEntered) VALUES (401, 'Sam', 'Roy', 40, 1, NOW())");
    $db->exec("INSERT INTO pledge_plg (plg_plgID, plg_FamID, plg_FYID, plg_date, plg_amount, plg_method, plg_PledgeOrPayment, plg_fundID, plg_NonDeductible, plg_GroupKey)
        VALUES (4, 40, 28, '2023-07-01', 25.00, 'CASH', 'Payment', 1, 0, 'cash|4')");
    $private = static fn (string $name): ReflectionMethod => new ReflectionMethod(CanadianDonationReceiptService::class, $name);
    $saveReview(40, [4 => 4], [4 => ['state' => 'none']]);
    // The fund fallback and the DRAFT marker print in the church's language, not the signed-in user's.
    $db->exec("INSERT INTO pledge_plg (plg_plgID, plg_FamID, plg_FYID, plg_date, plg_amount, plg_method, plg_PledgeOrPayment, plg_fundID, plg_NonDeductible, plg_GroupKey)
        VALUES (5, 40, 28, '2023-08-01', 10.00, 'CASH', 'Payment', NULL, 0, 'cash|5')");
    bind_textdomain_codeset('messages', 'UTF-8');
    writeMessagesCatalog($archive . '-locale', 'de_DE', ['Undesignated' => 'Nicht zugewiesen']);
    bindtextdomain('messages', $archive . '-locale');
    textdomain('messages');
    putenv('LANGUAGE=en_US');
    $churchLanguage = SystemConfig::getValue('sLanguage');
    SystemConfig::setValue('sLanguage', 'de_DE');
    $saveReview(40, [4 => 4, 5 => 5], [4 => ['state' => 'none'], 5 => ['state' => 'none']]);
    $undesignated = array_column($private('snapshot')->invoke(null, GivingStatementService::canadianBatch($answers(40, 'Sam Roy')), 40)['schedule'], 'fund');
    SystemConfig::setValue('sLanguage', $churchLanguage);
    Assert::contains('Nicht zugewiesen', $undesignated);
    Assert::notContains('Undesignated', $undesignated);
    $db->exec('DELETE FROM pledge_plg WHERE plg_plgID = 5');
    $batch = GivingStatementService::canadianBatch($answers(40, 'Sam Roy'));
    $prepared = $private('prepare')->invoke(null, $batch, 40, $private('snapshot')->invoke(null, $batch, 40), hash('sha256', 'race'), Propel::getWriteConnection('default'));
    Propel::enableInstancePooling();
    $loser = CanadianDonationReceiptQuery::create()->findPk($prepared->getId());
    $winner = CanadianReceiptArchiveService::store(2023, '2023-88', "%PDF-1.4\nwinner\n%%EOF");
    $db->prepare("UPDATE canadian_receipt_cdr SET cdr_State = 'issued', cdr_IssuedAt = NOW(), cdr_PdfRef = ?, cdr_PdfSha256 = ? WHERE cdr_ID = ?")
        ->execute([$winner['ref'], $winner['sha256'], $prepared->getId()]);
    $db->prepare("INSERT INTO canadian_receipt_event_cdre (cdre_cdr_ID, cdre_Year, cdre_Date, cdre_ActorPerId, cdre_Action, cdre_Detail) VALUES (?, 2023, NOW(), 1, 'issue', 'Issued 2023-88')")
        ->execute([$prepared->getId()]);
    Assert::same(CanadianDonationReceipt::STATE_PREPARED, $loser->getState());
    $late = $private('finalize')->invoke(null, $loser, TaxSignatureService::image(), '');
    Propel::disableInstancePooling();
    Assert::true($late['ok']);
    Assert::false(str_contains($late['message'], 'cancelled'));
    $raced = CanadianDonationReceiptQuery::create()->findPk($prepared->getId());
    Assert::same(CanadianDonationReceipt::STATE_ISSUED, $raced->getState());
    Assert::same($winner['ref'], $raced->getPdfRef());
    Assert::same(1, CanadianDonationReceiptEventQuery::create()->filterByReceiptId($raced->getId())->filterByAction('issue')->count());
    Assert::same([$winner['ref']], array_map(static fn (string $file): string => '2023/' . basename($file), glob($archive . '/2023/2023-88-*.pdf')));

    // Export and restore bring a lost original back byte for byte.
    $export = CanadianDonationReceiptService::export();
    $lost = $archive . '/' . CanadianDonationReceiptQuery::create()->findPk($issued['receiptId'])->getPdfRef();
    chmod($lost, 0600);
    unlink($lost);
    Assert::exception(fn (): array => CanadianDonationReceiptService::original($issued['receiptId']), RuntimeException::class);
    Assert::same(['restored' => 1, 'intact' => 2, 'rejected' => 0, 'absent' => 0], CanadianDonationReceiptService::restore($export));
    unlink($export);
    Assert::same($bytes, CanadianDonationReceiptService::original($issued['receiptId'])['bytes']);

    // History is stored as data and reads in the user's language.
    $issueEvent = CanadianDonationReceiptEventQuery::create()->filterByReceiptId($issued['receiptId'])->filterByAction('issue')->findOne();
    Assert::same('Receipt No. 2023-77-03 issued.', CanadianDonationReceiptService::eventText($issueEvent));

    foreach ([[str_repeat('//"', 100), 300], [str_repeat('é/""""""""', 30), 246]] as [$reason, $expectedLength]) {
        $data = ['stage' => 'preparation', 'serial' => $failedRow->getSerial(), 'reason' => $reason];
        $private('log')->invoke(null, 'fail', $failedRow, $data);
        $event = CanadianDonationReceiptEventQuery::create()->filterByReceiptId($failedRow->getId())
            ->filterByAction('fail')->orderById('desc')->findOne();
        $detail = $event->getDetail();
        Assert::true(mb_strlen($detail) <= 500);
        Assert::false(str_contains($detail, '\\/'));
        $stored = json_decode($detail, true, flags: JSON_THROW_ON_ERROR);
        $data['reason'] = mb_substr($reason, 0, $expectedLength);
        Assert::same($data, $stored);
    }

    // A one-year export holds only that year; its CSV cells never run as formulas and register.json keeps the text.
    CanadianDonationReceiptService::import(['serial' => '2024-F10', 'year' => '2024', 'familyId' => '10', 'kind' => 'annual', 'donorName' => '=HYPERLINK("http://example.com")',
        'issueDate' => '2024-12-31', 'evidence' => 'Paper copy', 'state' => 'cancelled', 'cancelReason' => '+1 spoiled'], [], null, $key('import-formula'));
    $export = CanadianDonationReceiptService::export(2024);
    $zip = new ZipArchive();
    $zip->open($export);
    $register = json_decode((string) $zip->getFromName('register.json'), true);
    Assert::same([2024], array_values(array_unique(array_column($register['receipts'], 'Year'))));
    Assert::contains('=HYPERLINK("http://example.com")', array_column($register['receipts'], 'DonorName'));
    $csv = array_values(array_filter(array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''), explode("\n", trim((string) $zip->getFromName('register.csv')))), static fn (array $row): bool => $row[0] === '2024-F10'))[0];
    Assert::same("\t=HYPERLINK(\"http://example.com\")", $csv[3]);
    Assert::same("\t+1 spoiled", $csv[12]);
    $zip->close();
    unlink($export);

    // A damaged original is reported as missing; a staging copy that cannot be written fails the export.
    $kept = CanadianDonationReceiptQuery::create()->findPk($issued['receiptId']);
    Assert::false(CanadianReceiptArchiveService::copyVerified((string) $kept->getPdfRef(), str_repeat('0', 64), $archive . '-unused.pdf'));
    Assert::exception(fn (): bool => CanadianReceiptArchiveService::copyVerified((string) $kept->getPdfRef(), (string) $kept->getPdfSha256(), $archive . '/missing-folder/copy.pdf'), RuntimeException::class);

    // A historical serial the serial index treats as equal to a generated one counts as used.
    CanadianDonationReceiptService::import(['serial' => '２０２３-99', 'year' => '2023', 'familyId' => '40', 'kind' => 'annual', 'donorName' => 'Sam Roy',
        'issueDate' => '2023-12-31', 'evidence' => 'Paper copy', 'state' => 'cancelled', 'cancelReason' => 'Spoiled'], [], null, $key('import-fullwidth'));
    Assert::same('2023-99-02', $private('nextSerial')->invoke(null, '2023-99', Propel::getWriteConnection('default')));

    // Gifts an import confirmed were not in ChurchCRM block the family-year until Finance matches them.
    $db->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered, fam_Envelope) VALUES (60, 'Wong', NOW(), 0)");
    $outside = CanadianDonationReceiptService::import(['serial' => 'OUT-1', 'year' => '2023', 'familyId' => '60', 'kind' => 'individual', 'donorName' => 'Kim Wong',
        'issueDate' => '2023-05-01', 'evidence' => 'Paper copy', 'state' => 'active', 'giftsOutsideLedger' => '1'], [], null, $key('import-outside'));
    $db->exec("INSERT INTO pledge_plg (plg_plgID, plg_FamID, plg_FYID, plg_date, plg_amount, plg_method, plg_PledgeOrPayment, plg_fundID, plg_NonDeductible, plg_GroupKey)
        VALUES (6, 60, 28, '2023-04-01', 100.00, 'CASH', 'Payment', 1, 0, 'cash|6')");
    $gift = PledgeQuery::create()->findPk(6);
    Assert::true(CanadianDonationReceiptService::needsMatching($outside));
    Assert::contains('OUT-1 covers gifts', implode(' ', CanadianDonationReceiptService::conflicts(60, 2023, [$gift])));
    Assert::contains('not in ChurchCRM', implode(' ', CanadianDonationReceiptService::reviewFlags([$outside])[$outside->getId()] ?? []));
    $refused(fn (): CanadianDonationReceipt => CanadianDonationReceiptService::matchGifts($outside->getId(), [], false), 'none of them');
    $refused(fn (): CanadianDonationReceipt => CanadianDonationReceiptService::matchGifts($outside->getId(), [4], false), 'Choose only payments');
    Assert::same([6], array_map(static fn (Pledge $payment): int => (int) $payment->getId(), CanadianDonationReceiptService::unreceiptedPayments($outside)));
    CanadianDonationReceiptService::matchGifts($outside->getId(), [6], false);
    Assert::false(CanadianDonationReceiptService::needsMatching($outside));
    Assert::same(['A payment is already on receipt No. OUT-1.'], CanadianDonationReceiptService::conflicts(60, 2023, [$gift]));
    $refused(fn (): CanadianDonationReceipt => CanadianDonationReceiptService::matchGifts($outside->getId(), [], true), 'no gifts left');
    $matched = CanadianDonationReceiptEventQuery::create()->filterByReceiptId($outside->getId())->filterByAction('match')->findOne();
    Assert::same('Matched to 1 payment in ChurchCRM.', CanadianDonationReceiptService::eventText($matched));

    // Each count of a register export takes its own plural form.
    $exportText = static fn (array $data): string => CanadianDonationReceiptService::eventText((new CanadianDonationReceiptEvent())->setAction('export')->setDetail(json_encode($data)));
    Assert::same('Register for 2023 exported: 1 receipt, 1 original.', $exportText(['year' => 2023, 'receipts' => 1, 'originals' => 1]));
    Assert::same('Register exported: 2 receipts, 0 originals.', $exportText(['receipts' => 2, 'originals' => 0]));

    // The detail page shows an imported receipt in Canadian dollars, and an issued one in the currency it was issued in.
    SystemConfig::setValue('sCurrencySymbol', '€');
    Assert::contains('$', CanadianDonationReceiptService::amount($outside, 10000));
    Assert::contains('$', CanadianDonationReceiptService::amount($kept, 4000));
    Assert::false(str_contains(CanadianDonationReceiptService::amount($kept, 4000), '€'));
    SystemConfig::setValue('sCurrencySymbol', '$');

    $meal = ['state' => 'known', 'amount' => '20.00', 'description' => 'Repas-bénéfice', 'evidence' => 'Caterer invoice 42'];
    $db->exec("UPDATE pledge_plg SET plg_amount = 100.00 WHERE plg_plgID = 3");
    $db->exec("INSERT INTO pledge_plg (plg_plgID, plg_FamID, plg_FYID, plg_date, plg_amount, plg_method, plg_PledgeOrPayment, plg_fundID, plg_NonDeductible, plg_GroupKey)
        VALUES (7, 30, 28, '2023-07-01', 15.00, 'CASH', 'Payment', 1, 0, 'meal'), (8, 30, 28, '2023-07-01', 35.00, 'CASH', 'Payment', 1, 20, 'meal')");
    $replace = static fn () => CanadianDonationReceiptService::replace($issued['receiptId'], $answers(30, 'Dana Lee') + ['reason' => 'Reviewed dinner benefit'], $key('split-replacement'));
    $refused($replace, 'non-deductible amount');
    $groups = [3 => 3, 7 => 7, 8 => 7];
    $saveReview(30, $groups, [3 => ['state' => 'none'], 7 => ['state' => 'unknown']]);
    $refused($replace, 'unknown advantage');
    $saveReview(30, $groups, [3 => ['state' => 'none'], 7 => $meal]);
    $db->exec("UPDATE pledge_plg SET plg_date = '2023-07-02' WHERE plg_plgID IN (7, 8)");
    $refused($replace, 'Changed payments must be reviewed again');
    $saveReview(30, $groups, [3 => ['state' => 'none'], 7 => $meal]);
    $result = $replace();
    Assert::true($result['ok']);
    Assert::notSame($issued['serial'], $result['serial']);
    $replacement = CanadianDonationReceiptQuery::create()->findPk($result['receiptId']);
    $snapshot = $replacement->getSnapshotData();
    Assert::same($issued['receiptId'], $replacement->getReplacesId());
    Assert::same($issued['serial'], $snapshot['replaces']);
    Assert::same([15000, 2000, 13000], [(int) $replacement->getGrossCents(), (int) $replacement->getAdvantageCents(), (int) $replacement->getEligibleCents()]);
    $benefit = array_values(array_filter($snapshot['actual_gifts'], static fn (array $gift): bool => $gift['advantage_cents'] > 0))[0];
    Assert::same($meal['description'], $benefit['description']);
    Assert::same($meal['evidence'], $benefit['evidence']);
    Assert::same([7 => 1500, 8 => 3500], $benefit['source_cents']);
    Assert::same('2023-07-02', $benefit['received_on']);
    Assert::same($bytes, CanadianDonationReceiptService::original($issued['receiptId'])['bytes']);

    // Deleting the family or a payment keeps the receipt and its coverage.
    $db->exec('DELETE FROM pledge_plg WHERE plg_FamID = 30');
    $db->exec('DELETE FROM person_per WHERE per_fam_ID = 30');
    $db->exec('DELETE FROM family_fam WHERE fam_ID = 30');
    $kept = CanadianDonationReceiptQuery::create()->findPk($issued['receiptId']);
    Assert::null($kept->getFamId());
    Assert::same(1, CanadianDonationReceiptSourceQuery::create()->filterByReceiptId($kept->getId())->count());
    Assert::same($bytes, CanadianDonationReceiptService::original($kept->getId())['bytes']);

    $db->exec("INSERT INTO donationfund_fun (fun_ID, fun_Active, fun_Name, fun_Description) VALUES
        (2, 'true', 'Missions & Outreach', ''), (3, 'true', 'Building Fund', '')");
    $demo = new DemoCanadaService();
    $demoDate = new DateTimeImmutable('2026-02-18');
    $demoCounts = $demo->importDonors($demoDate);
    Assert::same([9, 1, []], [$demoCounts['receipts'], $demoCounts['replacements'], $demoCounts['warnings']]);
    $demoReceipts = CanadianDonationReceiptQuery::create()->filterByYear(2025)->find();
    Assert::count(10, $demoReceipts);
    foreach ($demoReceipts as $demoReceipt) {
        $snapshot = $demoReceipt->getSnapshotData();
        Assert::true($snapshot['actual_gifts'] !== []);
        Assert::same(0, $snapshot['totals']['advantage_cents']);
    }
    $reload = $demo->importDonors($demoDate);
    Assert::same([0, 0, 0, []], [$reload['canadianPayments'], $reload['receipts'], $reload['replacements'], $reload['warnings']]);
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
    foreach ([$archive, $archive . '-signature', $archive . '-locale'] as $folder) {
        if (!is_dir($folder)) {
            continue;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : (chmod($file->getPathname(), 0600) && unlink($file->getPathname()));
        }
        rmdir($folder);
    }
}
