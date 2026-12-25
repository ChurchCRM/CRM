<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\UserPasskey;
use ChurchCRM\model\ChurchCRM\UserPasskeyQuery;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Service\StaffPasskeyService;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\SQLUtils;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$quiet = new Logger('test', [new NullHandler()]);
(new ReflectionProperty(LoggerUtils::class, 'authLogger'))->setValue(null, $quiet);
(new ReflectionProperty(LoggerUtils::class, 'appLogger'))->setValue(null, $quiet);

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'staff_passkey_service_test_' . bin2hex(random_bytes(6));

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

    $owner = UserQuery::create()->findPk(1);
    Assert::true($owner->getNeedPasswordChange());
    Assert::false(StaffPasskeyService::enrollmentAllowed($owner));
    $owner->setNeedPasswordChange(false)->save();
    Assert::true(StaffPasskeyService::enrollmentAllowed(UserQuery::create()->findPk(1)));
    Assert::false(StaffPasskeyService::enrollmentAllowed(null));

    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_DateEntered) VALUES (20, 'Jordan', 'Keeper', NOW())");
    $db->exec("INSERT INTO user_usr (usr_per_ID, usr_UserName, usr_NeedPasswordChange) VALUES (20, 'jordan', 0)");

    $hash = hash('sha256', 'staff-passkey-zero-counter');
    $passkey = (new UserPasskey())
        ->setUserId(1)
        ->setCredentialId('c3RhZmYtcGFzc2tleS16ZXJv')
        ->setCredentialHash($hash)
        ->setPublicKey('policy-test')
        ->setSignCount(0)
        ->setCreatedAt(new DateTimeImmutable('now'));
    $passkey->save();
    $passkeyId = (int) $passkey->getId();
    Assert::true(StaffPasskeyService::recordAssertionUse($passkeyId, 0, 0));
    Assert::true(StaffPasskeyService::recordAssertionUse($passkeyId, 0, 0));
    UserPasskeyQuery::create()->filterById($passkeyId)->delete();
    Assert::false(StaffPasskeyService::recordAssertionUse($passkeyId, 0, 0));

    $moved = (new UserPasskey())
        ->setUserId(1)
        ->setCredentialId('c3RhZmYtcGFzc2tleS1tb3ZlZA')
        ->setCredentialHash(hash('sha256', 'staff-passkey-moved'))
        ->setPublicKey('policy-test')
        ->setSignCount(0)
        ->setLabel('Desk key')
        ->setCreatedAt(new DateTimeImmutable('now'));
    $moved->save();
    $movedId = (int) $moved->getId();
    UserPasskeyQuery::create()->filterById($movedId)->update(['UserId' => 20]);
    $service = new StaffPasskeyService();
    Assert::false($service->remove(1, $movedId, $owner));
    Assert::same(20, (int) UserPasskeyQuery::create()->findPk($movedId)->getUserId());
    Assert::true($service->remove(20, $movedId, UserQuery::create()->findPk(20)));
    Assert::null(UserPasskeyQuery::create()->findPk($movedId));
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
