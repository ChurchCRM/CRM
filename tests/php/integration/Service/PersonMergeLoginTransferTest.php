<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Service\PersonMergeService;
use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'merge_login_transfer_test_' . bin2hex(random_bytes(6));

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

    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_DateEntered) VALUES
        (20, 'Jordan', 'Keeper', NOW()), (21, 'Jordan', 'Keeper', NOW())");
    $db->exec("INSERT INTO user_usr (usr_per_ID, usr_UserName) VALUES (21, 'jordan')");
    $db->exec("INSERT INTO user_settings (user_id, setting_name, setting_value) VALUES (21, 'ui.theme', 'dark')");
    $db->exec("INSERT INTO userconfig_ucfg (ucfg_per_id, ucfg_id, ucfg_name, ucfg_value, ucfg_tooltip, ucfg_cat)
        VALUES (21, 10, 'bAddEvent', '1', '', '')");
    $db->exec("INSERT INTO report_preset_rpp (rpp_per_ID, rpp_report, rpp_name, rpp_options)
        VALUES (21, 'directory', 'Members only', '{\"active\":true}')");

    // The duplicate holds the only login, so it moves to the kept person with everything keyed by it.
    $merge = new PersonMergeService();
    $plan = $merge->preview(PersonQuery::create()->findPk(20), PersonQuery::create()->findPk(21), 1);
    Assert::same([], $plan['blockers']);
    $merge->merge(20, 21, [], true, $plan['planHash'], 1);

    $owners = static fn (string $sql): array => array_map(intval(...), $db->query($sql)->fetchAll(PDO::FETCH_COLUMN));
    Assert::false(PersonQuery::create()->filterById(21)->exists());
    Assert::same([20], $owners("SELECT usr_per_ID FROM user_usr WHERE usr_UserName = 'jordan'"));
    Assert::same([20], $owners('SELECT user_id FROM user_settings WHERE user_id IN (20, 21)'));
    Assert::same([20], $owners('SELECT ucfg_per_id FROM userconfig_ucfg WHERE ucfg_per_id IN (20, 21)'));
    Assert::same(
        [[20, 'directory', 'Members only', '{"active":true}']],
        $db->query('SELECT rpp_per_ID, rpp_report, rpp_name, rpp_options FROM report_preset_rpp')->fetchAll(PDO::FETCH_NUM)
    );
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
