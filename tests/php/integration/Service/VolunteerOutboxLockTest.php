<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\Utils\SQLUtils;
use ChurchCRM\Volunteer\Service\VolunteerNotificationService;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'outbox_lock_test_' . bin2hex(random_bytes(6));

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

    $db->exec("INSERT INTO volunteer_notification_vntf (vntf_Type, vntf_per_ID, vntf_DedupeKey, vntf_ScheduledFor)
        VALUES ('pool_add', 1, 'lock-test', '2020-01-01 00:00:00')");
    $status = static fn (): string => (string) $db->query('SELECT vntf_Status FROM volunteer_notification_vntf')->fetchColumn();

    // Another runner, on its own connection, is delivering this database's outbox.
    $lock = "CONCAT('churchcrm-volunteer-outbox-', MD5(DATABASE()))";
    Assert::same(1, (int) $db->query("SELECT GET_LOCK($lock, 0)")->fetchColumn());
    Assert::same(['sent' => 0, 'skipped' => 0, 'failed' => 0], VolunteerNotificationService::drainOutbox());
    Assert::same('pending', $status(), 'a second runner leaves the row to the first');

    $db->query("SELECT RELEASE_LOCK($lock)");
    // Email is not configured, so a row the run handles is skipped instead of sent.
    Assert::same(['sent' => 0, 'skipped' => 1, 'failed' => 0], VolunteerNotificationService::drainOutbox());
    Assert::same('skipped', $status());
    Assert::same(1, (int) $db->query("SELECT IS_FREE_LOCK($lock)")->fetchColumn(), 'the run gives the lock back');
} finally {
    Propel::getServiceContainer()->closeConnections();
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
