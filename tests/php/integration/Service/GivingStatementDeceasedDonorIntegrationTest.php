<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\DonationFund;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\Service\GivingStatementService;
use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'giving_deceased_donor_' . bin2hex(random_bytes(6));

try {
    $admin->exec("CREATE DATABASE `$schema`");
    $db = new PDO($dsn . ';dbname=' . $schema, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $db);

    $container = Propel::getServiceContainer();
    $container->closeConnections();
    $container->setAdapterClass('default', 'mysql');
    $config = ['dsn' => $dsn . ';dbname=' . $schema, 'user' => $user, 'password' => $password];
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration($config);
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    Propel::disableInstancePooling();
    require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';
    SystemURLs::init('', ['http://localhost/'], APP_ROOT);
    SystemConfig::init();

    $familyA = (new Family())->setName('AlphaFamily')->setDateEntered(new DateTimeImmutable('now'));
    $familyA->save();
    $familyB = (new Family())->setName('BetaFamily')->setDateEntered(new DateTimeImmutable('now'));
    $familyB->save();

    $donor = (new Person())
        ->setFirstName('Eleanor')
        ->setLastName('Vance')
        ->setFamId((int) $familyA->getId())
        ->setFmrId(1)
        ->setDateDeceased(new DateTimeImmutable('2025-01-15'))
        ->setDateEntered(new DateTimeImmutable('now'));
    $donor->save();
    $donorId = (int) $donor->getId();

    $fund = (new DonationFund())->setName('General Test')->setActive('true');
    $fund->save();
    $fundId = (int) $fund->getId();

    foreach ([(int) $familyA->getId(), (int) $familyB->getId()] as $i => $famId) {
        $pledge = (new Pledge())
            ->setFamId($famId)
            ->setPerId($donorId)
            ->setFyId(27)
            ->setDate(new DateTimeImmutable('2025-06-01'))
            ->setAmount('50.00')
            ->setNonDeductible('0.00')
            ->setMethod('CASH')
            ->setFundId($fundId)
            ->setPledgeOrPayment('Payment')
            ->setGroupKey('deceased-test-' . $i);
        $pledge->save();
    }

    $criteria = GivingStatementService::criteriaFromQuery([
        'personId' => (string) $donorId,
        'DateStart' => '2025-01-01',
        'DateEnd' => '2025-12-31',
    ]);
    $groups = GivingStatementService::paymentsByStatement($criteria, GivingStatementService::MODE_INDIVIDUAL);

    Assert::same(['person-' . $donorId], array_keys($groups));
    Assert::count(2, $groups['person-' . $donorId]);

    $statements = GivingStatementService::families($groups, false, $criteria['singleDonorId']);
    Assert::count(1, $statements);
    Assert::contains('Eleanor', $statements[0]['salutation']);
    Assert::contains('Vance', $statements[0]['salutation']);

    [, $csvRows] = GivingStatementService::csv($groups, [], $criteria['singleDonorId']);
    Assert::count(2, $csvRows);
    Assert::contains('Eleanor', (string) $csvRows[0][1]);
    Assert::contains('Vance', (string) $csvRows[0][1]);

    // Also verify an explicitly selected deceased donor with no family retains their identity.
    $unaffiliatedDonor = (new Person())
        ->setFirstName('Arthur')
        ->setLastName('Pendelton')
        ->setFamId(null)
        ->setFmrId(1)
        ->setAddress1('42 Oak Lane')
        ->setDateDeceased(new DateTimeImmutable('2025-02-01'))
        ->setDateEntered(new DateTimeImmutable('now'));
    $unaffiliatedDonor->save();
    $unaffiliatedId = (int) $unaffiliatedDonor->getId();

    $unaffiliatedPledge = (new Pledge())
        ->setFamId(0)
        ->setPerId($unaffiliatedId)
        ->setFyId(27)
        ->setDate(new DateTimeImmutable('2025-07-01'))
        ->setAmount('75.00')
        ->setNonDeductible('0.00')
        ->setMethod('CASH')
        ->setFundId($fundId)
        ->setPledgeOrPayment('Payment')
        ->setGroupKey('deceased-unaffiliated-0');
    $unaffiliatedPledge->save();

    $unaffiliatedCriteria = GivingStatementService::criteriaFromQuery([
        'personId' => (string) $unaffiliatedId,
        'DateStart' => '2025-01-01',
        'DateEnd' => '2025-12-31',
    ]);
    $unaffiliatedGroups = GivingStatementService::paymentsByStatement($unaffiliatedCriteria, GivingStatementService::MODE_INDIVIDUAL);
    Assert::same(['person-' . $unaffiliatedId], array_keys($unaffiliatedGroups));

    $unaffiliatedStatements = GivingStatementService::families($unaffiliatedGroups, false, $unaffiliatedCriteria['singleDonorId']);
    Assert::count(1, $unaffiliatedStatements);
    Assert::contains('Arthur', $unaffiliatedStatements[0]['salutation']);
    Assert::contains('Pendelton', $unaffiliatedStatements[0]['salutation']);
    Assert::contains('42 Oak Lane', implode("\n", $unaffiliatedStatements[0]['address']));
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
