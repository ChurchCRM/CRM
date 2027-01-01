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

    // Minimal valid 1x1 PNG for TaxSignatureService
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=', true);
    mkdir($archive, 0770, true);
    SystemConfig::setValue('sCanadianReceiptArchivePath', $archive);
    SystemConfig::setValue('sCurrencySymbol', '$');
    SystemConfig::setValue('sChurchName', 'Grace Church');
    SystemConfig::setValue('sChurchAddress', '100 Main St');
    SystemConfig::setValue('sChurchCity', 'Toronto');
    SystemConfig::setValue('sChurchState', 'ON');
    SystemConfig::setValue('sChurchZip', 'M5V 1A1');
    SystemConfig::setValue('sChurchCountry', 'Canada');
    SystemConfig::setValue('sTaxRegistrationNumber', '123456789RR0001');
    SystemConfig::setValue('sTaxIssueLocation', 'Toronto, ON');
    SystemConfig::setValue('sTaxSigner', 'Jane Treasurer');
    SystemConfig::setValue('sCanadianReceiptReconciledYears', json_encode(['2024']));
    TaxSignatureService::saveUploaded($png);

    $db->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered, fam_Envelope, fam_Address1, fam_City, fam_State, fam_Zip, fam_Country)
        VALUES (10, 'Smith', NOW(), 42, '100 Main St', 'Toronto', 'ON', 'M5V 1A1', 'Canada'),
               (11, 'Jones', NOW(), 43, '200 Queen St', 'Toronto', 'ON', 'M5V 2B2', 'Canada')");
    $db->exec("INSERT INTO pledge_plg (plg_plgID, plg_FamID, plg_FYID, plg_date, plg_amount, plg_method, plg_PledgeOrPayment, plg_fundID, plg_NonDeductible, plg_GroupKey)
        VALUES (1, 10, 29, '2024-02-01', 30.00, 'CASH', 'Payment', 1, 0, 'cash|1'),
               (2, 11, 29, '2024-03-01', 20.00, 'CASH', 'Payment', 1, 0, 'cash|2')");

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
    $db->exec('UPDATE canadian_donation_receipt SET cdr_fam_id = 10, cdr_active_annual_key = NULL WHERE cdr_id = ' . (int) $r2->getId());

    // Ordinary duplicate issuance without ignoreReceiptId is still rejected.
    $p1 = PledgeQuery::create()->findPk(1);
    $p2 = PledgeQuery::create()->findPk(2);
    Assert::notSame([], CanadianDonationReceiptService::conflicts(10, 2024, [$p1, $p2]));

    // Replacing receipt 1 excludes pledge 2 (still on receipt 2) and succeeds without cancelling receipt 2.
    $review1 = GivingStatementService::canadianReview(['calendarYear' => '2024', 'family' => ['10']], (int) $r1->getId());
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
    $review2 = GivingStatementService::canadianReview(['calendarYear' => '2024', 'family' => ['10']], (int) $r2->getId());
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
    if (is_dir($archive)) {
        foreach (glob($archive . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($archive);
    }
}
