<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Plugins\MailChimp\MailChimpPlugin;
use ChurchCRM\Utils\SQLUtils;
use Composer\Autoload\ClassLoader;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

// "People not in <list>" offers people staff may add to a MailChimp list (#12870).
$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'mailchimp_candidates_test_' . bin2hex(random_bytes(6));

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

    $pluginLoader = new ClassLoader();
    $pluginLoader->addPsr4('ChurchCRM\\Plugins\\MailChimp\\', APP_ROOT . '/plugins/core/mailchimp/src');
    $pluginLoader->register();

    $db->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered, fam_DateDeactivated) VALUES
        (10, 'Active', NOW(), NULL), (20, 'Gone', NOW(), '2025-01-01')");
    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_fam_ID, per_Email, per_WorkEmail, per_DateDeceased, per_DateEntered) VALUES
        (101, 'Ann', 'Active', 10, 'ann@example.org', NULL, NULL, NOW()),
        (102, 'Ben', 'Active', 10, NULL, 'ben@work.example.org', NULL, NOW()),
        (103, 'Cal', 'Active', 10, 'cal@example.org', NULL, '2024-01-01', NOW()),
        (201, 'Dee', 'Gone', 20, 'dee@example.org', NULL, NULL, NOW()),
        (202, 'Eve', 'Gone', 20, NULL, 'eve@work.example.org', NULL, NOW()),
        (301, 'Fay', 'Single', NULL, 'fay@example.org', NULL, NULL, NOW()),
        (302, 'Gus', 'Single', NULL, NULL, NULL, NULL, NOW())");

    $ids = [];
    foreach (MailChimpPlugin::subscribeCandidates() as $person) {
        $ids[] = (int) $person->getId();
    }
    sort($ids);

    // Ann and Ben are in an active family, Fay has no family. Cal is deceased, Dee and Eve are
    // in a deactivated family (Eve by work email only), and Gus has no email.
    Assert::same([101, 102, 301], array_values(array_intersect($ids, [101, 102, 103, 201, 202, 301, 302])));
} finally {
    Propel::getServiceContainer()->closeConnections();
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
