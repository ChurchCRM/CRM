<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Service\PlacesRoleService;
use ChurchCRM\Utils\SQLUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'places_role_audit_test_' . bin2hex(random_bytes(6));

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

    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_DateEntered) VALUES (2, 'Pat', 'Places', NOW())");
    $db->exec('CREATE TEMPORARY TABLE user_copy SELECT * FROM user_usr WHERE usr_per_ID = 1');
    $db->exec("UPDATE user_copy SET usr_per_ID = 2, usr_UserName = 'pat.places', usr_apiKey = NULL, usr_PortalCalendarToken = NULL");
    $db->exec('INSERT INTO user_usr SELECT * FROM user_copy');

    $actor = UserQuery::create()->findPk(1);
    $target = UserQuery::create()->findPk(2);
    $service = new PlacesRoleService();
    $service->changeAssignment($actor, $target, true);
    $service->changeAssignment($actor, $target, false);

    $rows = $db->query('SELECT rau_Action, rau_Detail FROM role_audit_rau WHERE rau_Subject_usr_ID = 2 ORDER BY rau_ID')->fetchAll(PDO::FETCH_NUM);
    Assert::same(['role.assigned', 'role.revoked'], array_column($rows, 0));
    foreach ($rows as [$action, $detail]) {
        Assert::same(['role' => 'places-manager'], json_decode((string) $detail, true), "$action detail is the JSON object for the role");
    }
} finally {
    Propel::getServiceContainer()->closeConnections();
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
