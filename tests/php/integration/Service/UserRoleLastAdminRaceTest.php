<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Service\UserRoleService;
use ChurchCRM\Utils\SQLUtils;
use ChurchCRM\Utils\VersionUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

// Two administrators remove each other's role at the same moment, each on its own database
// connection (this process and a child). One of them must be refused.

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$isChild = ($argv[1] ?? '') === 'child';
$schema = $isChild ? $argv[2] : 'last_admin_race_' . bin2hex(random_bytes(6));

$connect = static function () use ($dsn, $user, $password, $schema): void {
    $container = Propel::getServiceContainer();
    $container->closeConnections();
    $container->setAdapterClass('default', 'mysql');
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $schema, 'user' => $user, 'password' => $password]);
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';
    SystemURLs::init('', ['http://localhost/'], APP_ROOT);
    SystemConfig::init(ConfigQuery::create()->find());
    // MariaDB 11.6.2+ has this on by default: a locking read of a row changed since the snapshot fails.
    $con = Propel::getWriteConnection('default');
    if ($con->query("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'")->fetch() !== false) {
        $con->exec('SET SESSION innodb_snapshot_isolation = ON');
    }
};
$login = static fn (int $id) => UserQuery::create()->findPk($id);
if ($isChild) {
    Tester\Environment::$checkAssertions = false;
    $connect();
    $con = Propel::getWriteConnection('default');
    // As the edit handler does it, or the create handler with a read between lock and save.
    $handler = $argv[3];
    $service = new UserRoleService();
    // Both handlers load these before the transaction.
    $actor = $login(3);
    $target = $login(2);
    echo "ready\n";
    try {
        $con->transaction(function () use ($con, $service, $actor, $target, $handler): void {
            if ($handler === 'create') {
                $service->lockRoleSave($actor, null, $con);
                $con->query('SELECT COUNT(*) FROM user_usr')->fetchColumn();
            }
            $service->saveRoles($actor, $target, [], null, $con);
        });
        echo 'removed';
    } catch (RuntimeException $e) {
        echo $e->getMessage();
    }
    exit;
}

$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
try {
    $admin->exec("CREATE DATABASE `$schema`");
    $db = new PDO($dsn . ';dbname=' . $schema, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $db);
    $db->prepare('INSERT INTO version_ver (ver_version, ver_update_start, ver_update_end) VALUES (?, NOW(), NOW())')->execute([VersionUtils::getInstalledVersion()]);
    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_DateEntered) VALUES (2, 'Ada', 'Admin', NOW()), (3, 'Ben', 'Admin', NOW())");
    $db->exec('CREATE TEMPORARY TABLE user_copy SELECT * FROM user_usr WHERE usr_per_ID = 1');
    foreach ([2 => 'ada.admin', 3 => 'ben.admin'] as $id => $name) {
        $db->exec("UPDATE user_copy SET usr_per_ID = $id, usr_UserName = '$name', usr_Admin = 0, usr_apiKey = NULL, usr_PortalCalendarToken = NULL");
        $db->exec('UPDATE user_copy SET usr_IsOwner = 0');
        $db->exec('INSERT INTO user_usr SELECT * FROM user_copy');
    }
    $db->exec("INSERT INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedBy_usr_ID, uro_AssignedAt) SELECT usr_per_ID, rol_ID, 1, NOW() FROM user_usr, role_rol WHERE usr_per_ID IN (2, 3) AND rol_Key = 'administrator'");
    // The seeded login must not count as an administrator here.
    $db->exec('UPDATE user_usr SET usr_Admin = 0, usr_IsOwner = 0 WHERE usr_per_ID = 1');
    $db->exec('DELETE uro FROM user_role_uro uro WHERE uro.uro_usr_ID = 1');
    $connect();

    $con = Propel::getWriteConnection('default');
    foreach (['edit', 'create'] as $handler) {
        $db->exec("INSERT IGNORE INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedBy_usr_ID, uro_AssignedAt) SELECT usr_per_ID, rol_ID, 1, NOW() FROM user_usr, role_rol WHERE usr_per_ID IN (2, 3) AND rol_Key = 'administrator'");
        $con->beginTransaction();
        (new UserRoleService())->saveRoles($login(2), $login(3), [], null, $con);

        $child = proc_open([PHP_BINARY, __FILE__, 'child', $schema, $handler], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        Assert::same("ready\n", fgets($pipes[1]), 'the second request starts');
        sleep(2);
        $waiting = proc_get_status($child)['running'];
        $con->commit();
        // Tester adds its own "OK" line to the child's output.
        $outcome = strtok(stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]), "\n");
        proc_close($child);

        Assert::true($waiting, 'the second save waits for the first: ' . $outcome);
        Assert::same('Church Administrator: You cannot give roles.', $outcome, 'refused from the committed data, not the old snapshot');
        Assert::same(1, (int) $db->query('SELECT COUNT(*) FROM user_role_uro WHERE uro_usr_ID IN (2, 3)')->fetchColumn());
    }
} finally {
    Propel::getServiceContainer()->closeConnections();
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
