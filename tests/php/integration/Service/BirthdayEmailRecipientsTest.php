<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\Service\BirthdayEmailService;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'birthday_email_test_' . bin2hex(random_bytes(6));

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
    SystemConfig::init(ConfigQuery::create()->find());
    SystemConfig::setValue('bEnableBirthdayEmails', '1');

    $today = new DateTimeImmutable('2026-06-07 12:00', DateTimeUtils::getConfiguredTimezone());
    $month = (int) $today->format('n');
    $day = (int) $today->format('j');

    $db->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered, fam_DateDeactivated) VALUES
        (10, 'Smith', NOW(), NULL), (20, 'Jones', NOW(), NOW())");
    $insert = $db->prepare('INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_fam_ID, per_cls_ID, per_Email,
        per_BirthMonth, per_BirthDay, per_DateDeceased, per_DateDeactivated, per_DateEntered)
        VALUES (?, ?, ?, ?, 1, ?, ?, ?, ?, ?, NOW())');
    foreach ([
        [101, 'Ann', 'Smith', 10, null, null],
        [102, 'Ben', 'Smith', 10, '2020-01-01', null],
        [103, 'Cora', 'Smith', 10, null, '2020-01-01 00:00:00'],
        [104, 'Dan', 'Smith', 10, null, null],
        [201, 'Eve', 'Jones', 20, null, null],
    ] as [$id, $first, $last, $family, $deceased, $deactivated]) {
        $insert->execute([$id, $first, $last, $family, strtolower($first) . '@example.org', $month, $day, $deceased, $deactivated]);
    }
    $db->exec("INSERT INTO record2property_r2p (r2p_pro_ID, r2p_record_ID, r2p_Value)
        VALUES ((SELECT cfg_value FROM config_cfg WHERE cfg_name = 'iDoNotEmailPropertyId'), 104, '')");

    BirthdayEmailService::run($today);

    // Email is not configured, so each message the run tries is logged as skipped instead of sent.
    $logged = $db->query("SELECT eml_per_ID, eml_Address FROM email_log_eml WHERE eml_Kind = 'birthday' ORDER BY eml_ID")->fetchAll(PDO::FETCH_NUM);
    Assert::same([[101, 'ann@example.org']], $logged, 'only the active, living, emailable person gets a birthday message');
} finally {
    Propel::getServiceContainer()->closeConnections();
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
