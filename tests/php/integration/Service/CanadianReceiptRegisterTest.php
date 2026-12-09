<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceipt;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceiptEventQuery;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceiptQuery;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceiptSourceQuery;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Service\CanadianDonationReceiptService;
use ChurchCRM\Service\CanadianReceiptArchiveService;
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

    // The retained row and its history cannot be rewritten or removed.
    Assert::exception(fn () => CanadianDonationReceiptQuery::create()->findPk($first->getId())->setDonorName('Someone else')->save(), Throwable::class);
    Assert::exception(fn () => CanadianDonationReceiptQuery::create()->findPk($first->getId())->delete(), Throwable::class);
    Assert::exception(fn () => CanadianDonationReceiptEventQuery::create()->findOne()->setDetail('edited')->save(), Throwable::class);
    Assert::exception(fn () => CanadianDonationReceiptEventQuery::create()->findOne()->delete(), Throwable::class);
    Assert::exception(fn () => CanadianDonationReceiptSourceQuery::create()->findOne()->delete(), Throwable::class);

    // Cancelling keeps the row and its number, and frees its payments.
    $refused(fn () => CanadianDonationReceiptService::cancel($second->getId(), ' ', $key('cancel-one')), 'reason');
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
    Assert::exception(fn () => CanadianDonationReceiptService::original($first->getId()), RuntimeException::class);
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
    $issue = static fn (string $name): array => CanadianDonationReceiptService::issue([
        'template' => 'canadian', 'calendarYear' => '2023', 'family' => ['30'], 'donorNames' => [30 => 'Dana Lee'], 'donorVerified' => [30 => '1'],
        'mixedDonors' => [30 => 'no'], 'signerAuthorized' => '1', 'monetaryOnly' => '1', 'receivedDatesVerified' => '1',
        'snapshot' => [30 => GivingStatementService::canadianReview(['year' => 2023, 'familyIds' => [30]])[0]['snapshot']],
    ], $key($name))[0];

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

    // Export and restore bring a lost original back byte for byte.
    $export = CanadianDonationReceiptService::export();
    $lost = $archive . '/' . CanadianDonationReceiptQuery::create()->findPk($issued['receiptId'])->getPdfRef();
    chmod($lost, 0600);
    unlink($lost);
    Assert::exception(fn () => CanadianDonationReceiptService::original($issued['receiptId']), RuntimeException::class);
    Assert::same(['restored' => 1, 'intact' => 1, 'rejected' => 0, 'absent' => 0], CanadianDonationReceiptService::restore($export));
    unlink($export);
    Assert::same($bytes, CanadianDonationReceiptService::original($issued['receiptId'])['bytes']);

    // Deleting the family or a payment keeps the receipt and its coverage.
    $db->exec('DELETE FROM pledge_plg WHERE plg_FamID = 30');
    $db->exec('DELETE FROM person_per WHERE per_fam_ID = 30');
    $db->exec('DELETE FROM family_fam WHERE fam_ID = 30');
    $kept = CanadianDonationReceiptQuery::create()->findPk($issued['receiptId']);
    Assert::null($kept->getFamId());
    Assert::same(1, CanadianDonationReceiptSourceQuery::create()->filterByReceiptId($kept->getId())->count());
    Assert::same($bytes, CanadianDonationReceiptService::original($kept->getId())['bytes']);
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
    foreach ([$archive, $archive . '-signature'] as $folder) {
        if (!is_dir($folder)) {
            continue;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : (chmod($file->getPathname(), 0600) && unlink($file->getPathname()));
        }
        rmdir($folder);
    }
}
