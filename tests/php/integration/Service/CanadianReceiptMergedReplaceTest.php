<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceipt;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceiptQuery;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Service\CanadianDonationReceiptService;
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
$schema = 'canadian_merged_replace_' . bin2hex(random_bytes(6));
$archive = sys_get_temp_dir() . '/churchcrm-merged-receipt-' . bin2hex(random_bytes(6));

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

    mkdir($archive, 0770, true);
    foreach ([
        'sChurchCountry' => 'CA',
        'sCharityLegalName' => 'Grace Church',
        'sCharityRegisteredAddress' => "100 Main St\nToronto ON M5V 1A1",
        'sCharityRegistrationNumber' => '123456789RR0001',
        'sReceiptIssueLocality' => 'Toronto, ON',
        'sTaxSigner' => 'Jane Treasurer',
        'sCurrencySymbol' => '$',
        'sCanadianReceiptArchivePath' => $archive,
        'sTaxSignatureStoragePath' => $archive . '-signature',
    ] as $setting => $value) {
        SystemConfig::setValue($setting, $value);
    }
    TaxSignatureService::setImageFromBase64(
        'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAHgAAAAoCAIAAAC6iKlyAAAAUklEQVR42u3QQQ0AAAgEoOtjJhsZ2hbOBxsJSPVwIApEi0a0aNEWRItGtGjRFkSLRrRo0YgWjWjRohEtGtGiRSNaNKJFi0a0aESLFo1o0Yj+ZwGy/zgts+HrHQAAAABJRU5ErkJggg=='
    );

    $db->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered, fam_Envelope, fam_Address1, fam_City, fam_State, fam_Zip, fam_Country)
        VALUES (10, 'Smith', NOW(), 42, '100 Main St', 'Toronto', 'ON', 'M5V 1A1', 'Canada'),
               (11, 'Jones', NOW(), 43, '200 Queen St', 'Toronto', 'ON', 'M5V 2B2', 'Canada')");
    $db->exec("INSERT INTO pledge_plg (plg_plgID, plg_FamID, plg_FYID, plg_date, plg_amount, plg_method, plg_PledgeOrPayment, plg_fundID, plg_NonDeductible, plg_GroupKey)
        VALUES (1, 10, 29, '2024-02-01', 30.00, 'CASH', 'Payment', 1, 0, 'cash|1'),
               (2, 11, 29, '2024-03-01', 20.00, 'CASH', 'Payment', 1, 0, 'cash|2')");
    CanadianDonationReceiptService::reconcileYear(2024, '');

    $key = static fn (string $name): string => substr(hash('sha256', $name), 0, 32);

    // Issue one annual receipt for each family before merge.
    $r1 = CanadianDonationReceiptService::import([
        'serial' => '2024-42-1', 'year' => '2024', 'familyId' => '10', 'kind' => 'annual', 'donorName' => 'Ann Smith',
        'issueDate' => '2024-12-31', 'evidence' => 'Issued pre-merge', 'state' => 'active',
    ], ['1'], null, $key('import-1'));
    $r2 = CanadianDonationReceiptService::import([
        'serial' => '2024-43-1', 'year' => '2024', 'familyId' => '11', 'kind' => 'annual', 'donorName' => 'Bob Jones',
        'issueDate' => '2024-12-31', 'evidence' => 'Issued pre-merge', 'state' => 'active',
    ], ['2'], null, $key('import-2'));

    // Simulate merging family 11 into family 10: kept family holds both issued annual receipts for 2024.
    $db->exec('UPDATE pledge_plg SET plg_FamID = 10 WHERE plg_FamID = 11');
    $stmt = $db->prepare('UPDATE canadian_receipt_cdr SET cdr_FamID = 10, cdr_ActiveAnnualKey = NULL WHERE cdr_ID = ?');
    $stmt->execute([(int) $r2->getId()]);

    // Ordinary duplicate issuance without ignoreReceiptId is still rejected.
    $p1 = PledgeQuery::create()->findPk(1);
    $p2 = PledgeQuery::create()->findPk(2);
    Assert::notSame([], CanadianDonationReceiptService::conflicts(10, 2024, [$p1, $p2]));

    // Replacing receipt 1 excludes pledge 2 (still on receipt 2) and succeeds without cancelling receipt 2.
    $review1 = GivingStatementService::canadianReview(['year' => 2024, 'familyIds' => [10]], (int) $r1->getId());
    Assert::same([], $review1[0]['registerProblems']);
    Assert::same(3000, $review1[0]['cents']);

    $rep1 = CanadianDonationReceiptService::replace((int) $r1->getId(), [
        'reason' => 'Fix donor name after merge',
        'signerAuthorized' => '1', 'monetaryOnly' => '1', 'receivedDatesVerified' => '1',
        'donorNames' => [10 => 'Ann Smith'], 'donorVerified' => [10 => '1'], 'mixedDonors' => [10 => 'no'],
        'snapshot' => [10 => $review1[0]['snapshot']],
    ], $key('replace-1'));
    Assert::true($rep1['ok'], $rep1['message']);
    $newR1 = CanadianDonationReceiptQuery::create()->findPk((int) $rep1['receiptId']);
    Assert::same(3000, (int) $newR1->getGrossCents());
    Assert::same(CanadianDonationReceipt::STATE_ISSUED, CanadianDonationReceiptQuery::create()->findPk((int) $r2->getId())->getState());

    // Replacing receipt 2 also succeeds without cancelling receipt 1's replacement, and excludes pledge 1.
    $review2 = GivingStatementService::canadianReview(['year' => 2024, 'familyIds' => [10]], (int) $r2->getId());
    Assert::same([], $review2[0]['registerProblems']);
    Assert::same(2000, $review2[0]['cents']);

    $rep2 = CanadianDonationReceiptService::replace((int) $r2->getId(), [
        'reason' => 'Fix address after merge',
        'signerAuthorized' => '1', 'monetaryOnly' => '1', 'receivedDatesVerified' => '1',
        'donorNames' => [10 => 'Bob Jones'], 'donorVerified' => [10 => '1'], 'mixedDonors' => [10 => 'no'],
        'snapshot' => [10 => $review2[0]['snapshot']],
    ], $key('replace-2'));
    Assert::true($rep2['ok'], $rep2['message']);
    $newR2 = CanadianDonationReceiptQuery::create()->findPk((int) $rep2['receiptId']);
    Assert::same(2000, (int) $newR2->getGrossCents());
    Assert::same(CanadianDonationReceipt::STATE_ISSUED, CanadianDonationReceiptQuery::create()->findPk((int) $newR1->getId())->getState());
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
    foreach ([$archive, $archive . '-signature'] as $dir) {
        if (is_dir($dir)) {
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }
}
