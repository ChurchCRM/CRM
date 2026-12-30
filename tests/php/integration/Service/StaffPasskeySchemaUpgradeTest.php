<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Service\PersonSignInService;
use ChurchCRM\Service\StaffPasskeyService;
use ChurchCRM\Service\UpgradeService;
use ChurchCRM\Utils\SQLUtils;
use ChurchCRM\Utils\VersionUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'staff_passkey_schema_' . bin2hex(random_bytes(6));

try {
    $admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $db = new PDO($dsn . ';dbname=' . $schema, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $db);
    $db->exec('DROP TABLE user_passkey_upk');
    $db->prepare('INSERT INTO version_ver (ver_version, ver_update_start, ver_update_end) VALUES (?, NOW(), NOW())')->execute([VersionUtils::getInstalledVersion()]);
    $table = $db->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $table->execute(['user_passkey_upk']);
    Assert::same(0, (int) $table->fetchColumn());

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
    VersionUtils::resetCache();

    Assert::true(UpgradeService::upgradeDatabaseVersion(false));
    $table->execute(['user_passkey_upk']);
    Assert::same(1, (int) $table->fetchColumn());

    $account = UserQuery::create()->findPk(1);
    $account->setNeedPasswordChange(false)->save();
    Assert::same([], (new StaffPasskeyService())->listForUser(1));

    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_DateEntered) VALUES (20, 'Jordan', 'Keeper', NOW())");
    $db->exec("INSERT INTO user_usr (usr_per_ID, usr_UserName, usr_NeedPasswordChange) VALUES (20, 'jordan', 0)");
    $removed = (new PersonSignInService())->disable(PersonQuery::create()->findPk(20), UserQuery::create()->findPk(1), 'schema check');
    Assert::same(0, $removed['passkeysRemoved']);
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
