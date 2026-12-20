<?php

declare(strict_types=1);

use ChurchCRM\Authorization\BuiltinRoles;
use ChurchCRM\Utils\SQLUtils;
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
    Assert::same([[1, 'email'], [1, 'legacy-administrator']], $assignments($db['fresh']));

    $upgrade = static fn () => SQLUtils::sqlImport(APP_ROOT . '/mysql/upgrade/7.9.1-builtin-roles.sql', $legacy);
    for ($run = 0; $run < 2; $run++) {
        $upgrade();
        $assertCatalog($legacy);
        Assert::same($originalAssignments, $assignments($legacy));
        Assert::same($switches, $legacy->query('SELECT * FROM user_usr')->fetchAll(PDO::FETCH_ASSOC));
        Assert::same($userConfigs, $legacy->query('SELECT * FROM userconfig_ucfg')->fetchAll(PDO::FETCH_ASSOC));
    }
} finally {
    foreach ($schemas as $schema) {
        $admin->exec("DROP DATABASE IF EXISTS `$schema`");
    }
}
