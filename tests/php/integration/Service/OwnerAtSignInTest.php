<?php

declare(strict_types=1);

use ChurchCRM\Authentication\AuthenticationProviders\LocalAuthentication;
use ChurchCRM\Authentication\Requests\LocalTwoFactorTokenRequest;
use ChurchCRM\Authentication\Requests\LocalUsernamePasswordRequest;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Utils\KeyManagerUtils;
use ChurchCRM\Utils\SQLUtils;
use ChurchCRM\Utils\VersionUtils;
use Defuse\Crypto\Crypto;
use PragmaRX\Google2FA\Google2FA;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$dbUser = getenv('UPGRADE_TEST_USER');
$dbPassword = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $dbUser, $dbPassword, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'owner_sign_in_test_' . bin2hex(random_bytes(6));

try {
    $admin->exec("CREATE DATABASE `$schema`");
    $db = new PDO($dsn . ';dbname=' . $schema, $dbUser, $dbPassword, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $db);
    $db->prepare('INSERT INTO version_ver (ver_version, ver_update_start, ver_update_end) VALUES (?, NOW(), NOW())')->execute([VersionUtils::getInstalledVersion()]);
    $container = Propel::getServiceContainer();
    $container->closeConnections();
    $container->setAdapterClass('default', 'mysql');
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $schema, 'user' => $dbUser, 'password' => $dbPassword]);
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    Propel::disableInstancePooling();
    require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';
    SystemURLs::init('', ['http://localhost/'], APP_ROOT);
    KeyManagerUtils::init(bin2hex(random_bytes(32)));
    $_SESSION = [];
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_DateEntered) VALUES (2, 'Stan', 'Staff', NOW())");
    $password = 'owner-test-value';
    $hash = password_hash($password, PASSWORD_BCRYPT);
    $userName = (string) $db->query('SELECT usr_UserName FROM user_usr WHERE usr_per_ID = 1')->fetchColumn();

    // One login, with the old Admin switch as given and no Owner.
    $church = static function (string $mode, int $adminSwitch = 1) use ($db, $hash): void {
        $db->exec('DELETE FROM user_role_uro');
        $db->exec('DELETE FROM role_audit_rau');
        $db->exec('DELETE FROM user_usr WHERE usr_per_ID <> 1');
        $db->prepare('UPDATE user_usr SET usr_Admin = ?, usr_IsOwner = 0, usr_Password = ?, usr_NeedPasswordChange = 0, usr_TwoFactorAuthSecret = NULL WHERE usr_per_ID = 1')->execute([$adminSwitch, $hash]);
        SystemConfig::init(ConfigQuery::create()->find());
        SystemConfig::setValue('sAuthorizationMode', $mode);
    };
    $signIn = static function () use ($userName, $password): LocalAuthentication {
        SystemConfig::init(ConfigQuery::create()->find());
        $provider = new LocalAuthentication();
        $provider->authenticate(new LocalUsernamePasswordRequest($userName, $password));

        return $provider;
    };
    $owners = static fn (): array => array_map(intval(...), $db->query('SELECT usr_per_ID FROM user_usr WHERE usr_IsOwner = 1')->fetchAll(PDO::FETCH_COLUMN));
    $mode = static fn (): string => (string) ($db->query("SELECT cfg_value FROM config_cfg WHERE cfg_name = 'sAuthorizationMode'")->fetchColumn() ?: 'both');
    $audits = static fn (): array => $db->query('SELECT rau_Action, rau_Actor_usr_ID, rau_Subject_usr_ID FROM role_audit_rau')->fetchAll(PDO::FETCH_NUM);
    $claimed = [['owner.changed', 1, 1]];
    $unchanged = static function (string $expectedMode, array $expectedOwners, string $case) use ($signIn, $owners, $mode, $audits): void {
        Assert::true($signIn()->validateUserSessionIsActive(false)->isAuthenticated, $case);
        Assert::same([$expectedMode, $expectedOwners, []], [$mode(), $owners(), $audits()], $case);
    };

    foreach (['roles-only', 'both'] as $start) {
        $church($start);
        Assert::same($start === 'both', UserQuery::create()->findPk(1)->isAdmin());
        $user = $signIn()->getCurrentUser();
        Assert::true($user->isAdmin(), 'the landing page sees an administrator');
        Assert::true((bool) $user->getIsOwner());
        Assert::true(UserQuery::create()->findPk(1)->isAdmin(), 'and so does the next request');
        Assert::same(['roles-only', [1]], [$mode(), $owners()]);
        $signIn();
        Assert::equal($claimed, $audits(), 'later sign-ins write nothing');
    }

    // The administrator role counts without the old switch.
    $church('both', 0);
    $db->exec("INSERT INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedAt) SELECT 1, rol_ID, NOW() FROM role_rol WHERE rol_Key = 'administrator'");
    $signIn();
    Assert::same(['roles-only', [1]], [$mode(), $owners()]);

    // Two-factor: the password alone changes nothing.
    $church('roles-only');
    $secret = (new Google2FA())->generateSecretKey(32);
    UserQuery::create()->findPk(1)->setTwoFactorAuthSecret(Crypto::encryptWithPassword($secret, KeyManagerUtils::getTwoFASecretKey()))->save();
    $provider = $signIn();
    Assert::same([], $owners());
    $enterCode = static fn () => $provider->authenticate(new class ((new Google2FA())->getCurrentOtp($secret)) extends LocalTwoFactorTokenRequest {
        public string $username = '';
    });
    $enterCode();
    Assert::true($provider->validateUserSessionIsActive(false)->isAuthenticated);
    Assert::same([1], $owners());

    $church('both', 0);
    $unchanged('both', [], 'not an administrator');

    foreach ([0, 1] as $otherIsOwner) {
        $church('both');
        $db->exec("INSERT INTO user_usr (usr_per_ID, usr_UserName, usr_Admin, usr_IsOwner) VALUES (2, 'stan.staff', $otherIsOwner, $otherIsOwner)");
        if ($otherIsOwner === 1) {
            $db->exec('UPDATE person_per SET per_DateDeceased = CURDATE() WHERE per_ID = 2');
        }
        $unchanged('both', $otherIsOwner === 1 ? [2] : [], $otherIsOwner === 1 ? 'an Owner who can no longer sign in' : 'several logins');
    }

    // A failure undoes the whole change and still signs the person in.
    $church('both');
    $db->exec("CREATE TRIGGER block_audit BEFORE INSERT ON role_audit_rau FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'blocked'");
    $unchanged('both', [], 'a failed write');
    $db->exec('DROP TRIGGER block_audit');
    $signIn();
    Assert::same(['roles-only', [1]], [$mode(), $owners()], 'the next sign-in tries again');
} finally {
    Propel::getServiceContainer()->closeConnections();
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
