<?php

declare(strict_types=1);

use ChurchCRM\Authorization\BuiltinRoles;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\Service\UserService;
use ChurchCRM\Utils\SQLUtils;
use ChurchCRM\Utils\VersionUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$suffix = bin2hex(random_bytes(6));
$schemas = ['legacy' => 'roles_legacy_' . $suffix, 'fresh' => 'roles_fresh_' . $suffix];

try {
    $db = [];
    foreach ($schemas as $key => $schema) {
        $admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $db[$key] = new PDO($dsn . ';dbname=' . $schema, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $db['fresh']);
    $db['fresh']->prepare('INSERT INTO version_ver (ver_version, ver_update_start, ver_update_end) VALUES (?, NOW(), NOW())')->execute([VersionUtils::getInstalledVersion()]);
    SQLUtils::sqlImport(dirname(__DIR__) . '/fixtures/Install-7.8.8.sql', $db['legacy']);
    SQLUtils::sqlImport(APP_ROOT . '/mysql/upgrade/7.9.0-places-role.sql', $db['legacy']);
    $legacy = $db['legacy'];
    $legacy->exec("INSERT INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedAt) SELECT 1, rol_ID, NOW() FROM role_rol WHERE rol_Key = 'places-manager'");

    $assignments = static fn (PDO $connection): array => $connection->query('SELECT uro_usr_ID, rol_Key FROM user_role_uro JOIN role_rol ON uro_rol_ID = rol_ID ORDER BY 1, 2')->fetchAll(PDO::FETCH_NUM);
    $switches = $legacy->query('SELECT * FROM user_usr')->fetchAll(PDO::FETCH_ASSOC);
    $userConfigs = $legacy->query('SELECT * FROM userconfig_ucfg')->fetchAll(PDO::FETCH_ASSOC);
    $originalAssignments = $assignments($legacy);

    $expectedRoles = array_keys(BuiltinRoles::all());
    sort($expectedRoles);
    $expectedGrants = [];
    foreach (BuiltinRoles::all() as $key => $grants) {
        foreach ($grants as $grant) {
            $expectedGrants[] = [$key, $grant['permission'], $grant['scope']];
        }
    }
    sort($expectedGrants);

    $assertCatalog = static function (PDO $connection) use ($expectedRoles, $expectedGrants): void {
        $roles = $connection->query("SELECT rol_Key FROM role_rol WHERE rol_Kind = 'builtin'")->fetchAll(PDO::FETCH_COLUMN);
        sort($roles);
        Assert::same($expectedRoles, $roles);
        $grants = $connection->query('SELECT rol_Key, rgr_Permission, rgr_Scope FROM role_grant_rgr JOIN role_rol ON rgr_rol_ID = rol_ID')->fetchAll(PDO::FETCH_NUM);
        sort($grants);
        Assert::same($expectedGrants, $grants);
    };

    $assertCatalog($db['fresh']);
    // A new church starts on roles only, and its Owner needs none.
    Assert::same([], $assignments($db['fresh']));
    Assert::same(['roles-only'], $db['fresh']->query("SELECT cfg_value FROM config_cfg WHERE cfg_name = 'sAuthorizationMode'")->fetchAll(PDO::FETCH_COLUMN));
    Assert::same([0], array_map('intval', $db['fresh']->query('SELECT usr_Admin FROM user_usr')->fetchAll(PDO::FETCH_COLUMN)));

    $upgrade = static fn () => SQLUtils::sqlImport(APP_ROOT . '/mysql/upgrade/7.10.0-builtin-roles.sql', $legacy);
    for ($run = 0; $run < 2; $run++) {
        $upgrade();
        $assertCatalog($legacy);
        Assert::same($originalAssignments, $assignments($legacy));
        Assert::same($switches, $legacy->query('SELECT * FROM user_usr')->fetchAll(PDO::FETCH_ASSOC));
        Assert::same($userConfigs, $legacy->query('SELECT * FROM userconfig_ucfg')->fetchAll(PDO::FETCH_ASSOC));
    }

    // The install administrator is the Owner. An upgrade makes a church's only login the Owner, if it is an administrator.
    $owners = static fn (PDO $connection): array => $connection->query('SELECT usr_per_ID FROM user_usr WHERE usr_IsOwner = 1')->fetchAll(PDO::FETCH_COLUMN);
    Assert::same([1], $owners($db['fresh']));
    $setOwner = static fn () => SQLUtils::sqlImport(APP_ROOT . '/mysql/upgrade/7.10.0-owner.sql', $legacy);
    $mode = static fn (PDO $connection): array => $connection->query("SELECT cfg_value FROM config_cfg WHERE cfg_name = 'sAuthorizationMode'")->fetchAll(PDO::FETCH_COLUMN);
    $legacy->exec('UPDATE user_usr SET usr_Admin = 0');
    $setOwner();
    Assert::same([], $owners($legacy), 'an upgrade raises nobody');
    Assert::same([], $mode($legacy), 'without an Owner, old permissions keep working');
    $legacy->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_DateEntered) VALUES (2, 'Second', 'Login', NOW())");
    $legacy->exec("INSERT INTO user_usr (usr_per_ID, usr_UserName, usr_Admin) VALUES (2, 'second.login', 0)");
    $legacy->exec('UPDATE user_usr SET usr_Admin = 1 WHERE usr_per_ID = 1');
    $setOwner();
    Assert::same([], $owners($legacy), 'with several logins an administrator chooses');
    Assert::same([], $mode($legacy), 'with several logins, old permissions keep working');
    $legacy->exec('DELETE FROM user_usr WHERE usr_per_ID = 2');
    $setOwner();
    $setOwner();
    Assert::same([1], $owners($legacy));
    Assert::same(['roles-only'], $mode($legacy), 'the only login is the Owner, so the church uses roles only');

    // A role administrator must remain protected when the other administrator
    // holds only the legacy switch and roles-only mode is active.
    $db['fresh']->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_DateEntered) VALUES (2, 'Legacy', 'Admin', NOW())");
    $db['fresh']->exec("INSERT INTO user_usr (usr_per_ID, usr_UserName, usr_Admin) VALUES (2, 'legacy.admin', 1)");
    $container = Propel::getServiceContainer();
    $container->closeConnections();
    $container->setAdapterClass('default', 'mysql');
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $schemas['fresh'], 'user' => $user, 'password' => $password]);
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    Propel::disableInstancePooling();
    require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';
    SystemURLs::init('', ['http://localhost/'], APP_ROOT);
    SystemConfig::init(ConfigQuery::create()->find());
    SystemConfig::setValue('sAuthorizationMode', 'both');

    $users = new UserService();
    Assert::false($users->isLastSignInCapableAdmin(1));
    Assert::false($users->isLastSignInCapableAdmin(2));
    Assert::false($users->isLastAdmin(1));

    Assert::same(['legacy.admin'], array_values($users->getLoginsRelyingOnLegacyPermissions()));
    $db['fresh']->exec('INSERT INTO person_signin_psi (psi_per_ID, psi_SignInDisabled) VALUES (2, 1)');
    Assert::same([], $users->getLoginsRelyingOnLegacyPermissions());
    $db['fresh']->exec('DELETE FROM person_signin_psi WHERE psi_per_ID = 2');
    $db['fresh']->exec("INSERT INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedAt) SELECT 2, rol_ID, NOW() FROM role_rol WHERE rol_Key = 'legacy-administrator'");
    Assert::same([], $users->getLoginsRelyingOnLegacyPermissions());
    $db['fresh']->exec('DELETE FROM user_role_uro WHERE uro_usr_ID = 2');

    SystemConfig::setValue('sAuthorizationMode', 'roles-only');
    Assert::true($users->isLastSignInCapableAdmin(1));
    Assert::true($users->isLastAdmin(1));
    Assert::false($users->isLastSignInCapableAdmin(2));
    Assert::false($users->isLastAdmin(2));
} finally {
    Propel::getServiceContainer()->closeConnections();
    foreach ($schemas as $schema) {
        $admin->exec("DROP DATABASE IF EXISTS `$schema`");
    }
}
