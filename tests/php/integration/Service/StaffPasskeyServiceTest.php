<?php

declare(strict_types=1);

use ChurchCRM\Authentication\SignInThrottle;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Exceptions\StaffPasskeyManagementBlockedException;
use ChurchCRM\Exceptions\StaffPasskeyOwnerProtectedException;
use ChurchCRM\Service\PersonSignInService;
use ChurchCRM\model\ChurchCRM\Map\UserTableMap;
use ChurchCRM\Service\RateLimiter;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\UserPasskey;
use ChurchCRM\model\ChurchCRM\UserPasskeyQuery;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Service\PersonMergeService;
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

    $jordan = UserQuery::create()->findPk(20);
    $stamp = hash('sha256', (string) $jordan->getPassword());
    Assert::true(StaffPasskeyService::passwordStampMatches($stamp, (string) $jordan->getPassword()));
    $jordan->setPassword('replacement-login-hash')->save();
    $replaced = UserQuery::create()->findPk(20);
    Assert::false(StaffPasskeyService::passwordStampMatches($stamp, (string) $replaced->getPassword()));
    Assert::false(StaffPasskeyService::passwordStampMatches(null, (string) $replaced->getPassword()));

    $stale = UserQuery::create()->findPk(20);
    Assert::true(StaffPasskeyService::signInAllowed($stale));
    SignInThrottle::lockAccount(UserQuery::create()->findPk(20), 900);
    Assert::true(StaffPasskeyService::signInAllowed($stale));
    $connection = Propel::getWriteConnection(UserTableMap::DATABASE_NAME);
    $connection->beginTransaction();
    $locked = UserQuery::create()->filterByPersonId(20)->lockForUpdate()->findOne($connection);
    Assert::false(StaffPasskeyService::signInAllowed($locked));
    $connection->commit();
    SignInThrottle::unlockAccount(UserQuery::create()->findPk(20));

    $held = (new UserPasskey())
        ->setUserId(20)
        ->setCredentialId('c3RhZmYtcGFzc2tleS1oZWxk')
        ->setCredentialHash(hash('sha256', 'staff-passkey-held'))
        ->setPublicKey('policy-test')
        ->setSignCount(0)
        ->setLabel('Held key')
        ->setCreatedAt(new DateTimeImmutable('now'));
    $held->save();
    $heldId = (int) $held->getId();
    UserQuery::create()->findPk(20)->setNeedPasswordChange(true)->save();
    $blocked = false;
    try {
        $service->remove(20, $heldId, UserQuery::create()->findPk(20));
    } catch (StaffPasskeyManagementBlockedException $e) {
        $blocked = true;
        Assert::same(gettext('Set a new password before managing passkeys.'), $e->getMessage());
    }
    Assert::true($blocked);
    Assert::true(UserPasskeyQuery::create()->filterById($heldId)->exists());
    Assert::true($service->remove(20, $heldId, UserQuery::create()->findPk(1)));
    Assert::null(UserPasskeyQuery::create()->findPk($heldId));
    UserQuery::create()->findPk(20)->setNeedPasswordChange(false)->save();

    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_DateEntered) VALUES
        (21, 'Riley', 'Kept', NOW()), (22, 'Riley', 'Kept', NOW())");
    $db->exec("INSERT INTO user_usr (usr_per_ID, usr_UserName, usr_NeedPasswordChange, usr_Password) VALUES (22, 'riley', 0, 'duplicate-hash')");
    $db->exec("INSERT INTO person_signin_psi (psi_per_ID, psi_SignInDisabled) VALUES (21, 1)");
    $carried = (new UserPasskey())
        ->setUserId(22)
        ->setCredentialId('c3RhZmYtcGFzc2tleS1jYXJyeQ')
        ->setCredentialHash(hash('sha256', 'staff-passkey-carry'))
        ->setPublicKey('policy-test')
        ->setSignCount(0)
        ->setCreatedAt(new DateTimeImmutable('now'));
    $carried->save();
    $merge = new PersonMergeService();
    $plan = $merge->preview(PersonQuery::create()->findPk(21), PersonQuery::create()->findPk(22), 1);
    Assert::same([], $plan['blockers']);
    $merge->merge(21, 22, [], true, $plan['planHash'], 1);
    Assert::same([21], array_map('intval', $db->query("SELECT usr_per_ID FROM user_usr WHERE usr_UserName = 'riley'")->fetchAll(PDO::FETCH_COLUMN)));
    Assert::same(0, (int) $db->query('SELECT COUNT(*) FROM user_passkey_upk WHERE upk_usr_ID IN (21, 22)')->fetchColumn());

    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_DateEntered) VALUES
        (23, 'Casey', 'Open', NOW()), (24, 'Casey', 'Open', NOW())");
    $db->exec("INSERT INTO user_usr (usr_per_ID, usr_UserName, usr_NeedPasswordChange, usr_Password) VALUES (24, 'casey', 0, 'open-hash')");
    $kept = (new UserPasskey())
        ->setUserId(24)
        ->setCredentialId('c3RhZmYtcGFzc2tleS1rZXB0')
        ->setCredentialHash(hash('sha256', 'staff-passkey-kept'))
        ->setPublicKey('policy-test')
        ->setSignCount(0)
        ->setCreatedAt(new DateTimeImmutable('now'));
    $kept->save();
    $openPlan = $merge->preview(PersonQuery::create()->findPk(23), PersonQuery::create()->findPk(24), 1);
    Assert::same([], $openPlan['blockers']);
    $merge->merge(23, 24, [], true, $openPlan['planHash'], 1);
    Assert::same([23], array_map('intval', $db->query('SELECT upk_usr_ID FROM user_passkey_upk WHERE upk_CredentialHash = ' . $db->quote(hash('sha256', 'staff-passkey-kept')))->fetchAll(PDO::FETCH_COLUMN)));

    $db->exec("UPDATE user_usr SET usr_Password = 'pool-start', usr_FailedLogins = 0, usr_NeedPasswordChange = 0 WHERE usr_per_ID = 20");
    Propel::enableInstancePooling();
    UserTableMap::clearInstancePool();
    $lockUser = new ReflectionMethod(StaffPasskeyService::class, 'lockUser');
    $cached = UserQuery::create()->findPk(20);
    $stamp = hash('sha256', (string) $cached->getPassword());
    $db->exec("UPDATE user_usr SET usr_Password = 'pool-replaced' WHERE usr_per_ID = 20");
    Assert::true(StaffPasskeyService::passwordStampMatches($stamp, (string) UserQuery::create()->findPk(20)->getPassword()));
    $connection = Propel::getWriteConnection(UserTableMap::DATABASE_NAME);
    $connection->beginTransaction();
    $fresh = $lockUser->invoke(null, 20, $connection);
    $connection->commit();
    Assert::false(StaffPasskeyService::passwordStampMatches($stamp, (string) $fresh->getPassword()));
    Assert::true(Propel::isInstancePoolingEnabled());

    UserTableMap::clearInstancePool();
    $cached = UserQuery::create()->findPk(20);
    Assert::true(StaffPasskeyService::signInAllowed($cached));
    $max = SignInThrottle::maxFailedLogins();
    $db->exec('UPDATE user_usr SET usr_FailedLogins = ' . $max . ' WHERE usr_per_ID = 20');
    $lockout = new RateLimiter(SignInThrottle::BUCKET_LOCKOUT, 1, max(1, SystemConfig::getIntValue('iLoginLockoutMinutes')) * 60);
    $lockout->clear('20');
    $lockout->hit('20');
    Assert::true(StaffPasskeyService::signInAllowed(UserQuery::create()->findPk(20)));
    $connection->beginTransaction();
    $fresh = $lockUser->invoke(null, 20, $connection);
    $connection->commit();
    Assert::false(StaffPasskeyService::signInAllowed($fresh));
    Assert::true(Propel::isInstancePoolingEnabled());
    $db->exec('UPDATE user_usr SET usr_FailedLogins = 0 WHERE usr_per_ID = 20');
    $lockout->clear('20');

    UserTableMap::clearInstancePool();
    $cached = UserQuery::create()->findPk(20);
    Assert::false((bool) $cached->getNeedPasswordChange());
    $pooledKey = (new UserPasskey())
        ->setUserId(20)
        ->setCredentialId('c3RhZmYtcGFzc2tleS1wb29s')
        ->setCredentialHash(hash('sha256', 'staff-passkey-pool'))
        ->setPublicKey('policy-test')
        ->setSignCount(0)
        ->setCreatedAt(new DateTimeImmutable('now'));
    $pooledKey->save();
    $pooledId = (int) $pooledKey->getId();
    $db->exec('UPDATE user_usr SET usr_NeedPasswordChange = 1 WHERE usr_per_ID = 20');
    Assert::false((bool) UserQuery::create()->findPk(20)->getNeedPasswordChange());
    $blocked = false;
    try {
        $service->remove(20, $pooledId, UserQuery::create()->findPk(20));
    } catch (StaffPasskeyManagementBlockedException $e) {
        $blocked = true;
        Assert::same(gettext('Set a new password before managing passkeys.'), $e->getMessage());
    }
    Assert::true($blocked);
    Assert::true(UserPasskeyQuery::create()->filterById($pooledId)->exists());
    Assert::true(Propel::isInstancePoolingEnabled());

    Propel::disableInstancePooling();
    $connection->beginTransaction();
    $lockUser->invoke(null, 20, $connection);
    $connection->commit();
    Assert::false(Propel::isInstancePoolingEnabled());

    $db->exec('UPDATE user_usr SET usr_NeedPasswordChange = 0, usr_IsOwner = 0 WHERE usr_per_ID = 20');
    Propel::enableInstancePooling();
    UserTableMap::clearInstancePool();
    $_SESSION = [];
    $jordan = UserQuery::create()->findPk(20);
    StaffPasskeyService::rememberSignIn($jordan);
    Assert::true($service->hasRecentSignIn($jordan));
    $ceremonyVersion = StaffPasskeyService::sessionVersion(20);
    $signIn = new PersonSignInService();
    $signIn->disable(PersonQuery::create()->findPk(20), UserQuery::create()->findPk(1), 'left the office');
    $signIn->enable(PersonQuery::create()->findPk(20), UserQuery::create()->findPk(1));
    Assert::false($service->hasRecentSignIn(UserQuery::create()->findPk(20)));
    $connection = Propel::getWriteConnection(UserTableMap::DATABASE_NAME);
    $connection->beginTransaction();
    Assert::false(StaffPasskeyService::enrollmentVersionCurrent(20, $ceremonyVersion, $connection));
    $connection->commit();

    $ownerKey = (new UserPasskey())
        ->setUserId(20)
        ->setCredentialId('c3RhZmYtcGFzc2tleS1vd25lcg')
        ->setCredentialHash(hash('sha256', 'staff-passkey-owner'))
        ->setPublicKey('policy-test')
        ->setSignCount(0)
        ->setCreatedAt(new DateTimeImmutable('now'));
    $ownerKey->save();
    $ownerKeyId = (int) $ownerKey->getId();
    $db->exec('UPDATE user_usr SET usr_IsOwner = 1 WHERE usr_per_ID = 20');
    UserTableMap::clearInstancePool();
    $ownerBlocked = false;
    try {
        $service->remove(20, $ownerKeyId, UserQuery::create()->findPk(1));
    } catch (StaffPasskeyOwnerProtectedException $e) {
        $ownerBlocked = true;
    }
    Assert::true($ownerBlocked);
    Assert::true(UserPasskeyQuery::create()->filterById($ownerKeyId)->exists());
    $disableBlocked = false;
    try {
        (new PersonSignInService())->disable(PersonQuery::create()->findPk(20), UserQuery::create()->findPk(1), 'owner');
    } catch (DomainException $e) {
        $disableBlocked = $e->getCode() === 403;
    }
    Assert::true($disableBlocked);
    Assert::true(UserPasskeyQuery::create()->filterById($ownerKeyId)->exists());
    $db->exec('UPDATE user_usr SET usr_IsOwner = 0 WHERE usr_per_ID = 20');

    $resetUser = UserQuery::create()->findPk(20);
    StaffPasskeyService::containFailedPasswordReset($resetUser);
    Assert::false(StaffPasskeyService::signInAllowed(UserQuery::create()->findPk(20)));
    Assert::false(UserPasskeyQuery::create()->filterById($ownerKeyId)->exists());
    $db->exec('UPDATE user_usr SET usr_FailedLogins = 0 WHERE usr_per_ID = 20');
    (new RateLimiter(SignInThrottle::BUCKET_LOCKOUT, 1, SignInThrottle::lockoutSeconds()))->clear('20');

    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_DateEntered) VALUES (25, 'Casey', 'Kept', NOW()), (26, 'Casey', 'Copy', NOW())");
    $db->exec("INSERT INTO user_usr (usr_per_ID, usr_UserName, usr_NeedPasswordChange, usr_Password) VALUES (26, 'casey-copy', 0, 'copy-hash')");
    $mergeKey = (new UserPasskey())
        ->setUserId(26)
        ->setCredentialId('c3RhZmYtcGFzc2tleS1tZXJnZS1yYWNl')
        ->setCredentialHash(hash('sha256', 'staff-passkey-merge-race'))
        ->setPublicKey('policy-test')
        ->setSignCount(0)
        ->setCreatedAt(new DateTimeImmutable('now'));
    $mergeKey->save();
    $db->exec('INSERT INTO person_signin_psi (psi_per_ID, psi_SessionVersion, psi_SignInDisabled) VALUES (25, 0, 0)');
    $snapshot = new PDO($dsn . ';dbname=' . $schema, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $snapshot->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $snapshot->beginTransaction();
    Assert::same(0, (int) $snapshot->query('SELECT psi_SignInDisabled FROM person_signin_psi WHERE psi_per_ID = 25')->fetchColumn());
    (new PersonSignInService())->disable(PersonQuery::create()->findPk(25), UserQuery::create()->findPk(1), 'revoked');
    Assert::same(0, (int) $snapshot->query('SELECT psi_SignInDisabled FROM person_signin_psi WHERE psi_per_ID = 25')->fetchColumn());
    $snapshot->commit();
    // A locking read that is the transaction's first access sees the committed row.
    // Locking after the stale read above raises MariaDB error 1020 when snapshot isolation is on.
    $lockedRead = new PDO($dsn . ';dbname=' . $schema, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $lockedRead->beginTransaction();
    Assert::same(1, (int) $lockedRead->query('SELECT psi_SignInDisabled FROM person_signin_psi WHERE psi_per_ID = 25 FOR UPDATE')->fetchColumn());
    $lockedRead->commit();
    $merge->merge(25, 26, [], true, $merge->preview(PersonQuery::create()->findPk(25), PersonQuery::create()->findPk(26), 1)['planHash'], 1);
    Assert::same(0, (int) $db->query('SELECT COUNT(*) FROM user_passkey_upk WHERE upk_usr_ID IN (25, 26)')->fetchColumn());
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
