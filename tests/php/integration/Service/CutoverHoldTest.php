<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\RoleCutover;
use ChurchCRM\Service\RoleCutoverException;
use ChurchCRM\Service\UpgradeService;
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
$schemas = [];
$tempRoot = sys_get_temp_dir() . '/crm-cutover-hold-' . bin2hex(random_bytes(6));
mkdir($tempRoot . '/mysql/upgrade', 0700, true);
mkdir($tempRoot . '/scripts', 0700, true);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start(['use_cookies' => false, 'cache_limiter' => '']);
}

$newDatabase = static function (string $version = '7.8.0') use ($dsn, $admin, $user, $password, &$schemas): PDO {
    $name = 'cutover_hold_' . bin2hex(random_bytes(6));
    $admin->exec("CREATE DATABASE `$name`");
    $schemas[] = $name;
    $db = new PDO($dsn . ';dbname=' . $name, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('CREATE TABLE version_ver (ver_ID INT AUTO_INCREMENT PRIMARY KEY, ver_version VARCHAR(50) UNIQUE, ver_update_start DATETIME, ver_update_end DATETIME)');
    $db->exec('CREATE TABLE request_runs (id INT PRIMARY KEY)');
    $db->exec('INSERT INTO version_ver (ver_version) VALUES (' . $db->quote($version) . ')');
    $container = Propel::getServiceContainer();
    $container->closeConnections();
    $container->setAdapterClass('default', 'mysql');
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $name, 'user' => $user, 'password' => $password]);
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    Propel::disableInstancePooling();
    require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';

    return $db;
};

$columnCount = static function (PDO $db): int {
    return (int) $db->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_usr'
           AND COLUMN_NAME IN ('usr_Admin','usr_AddRecords','usr_EditRecords','usr_DeleteRecords','usr_ManageGroups','usr_Finance','usr_ManageFundraisers','usr_ManageMinistries','usr_ManageMyMinistries','usr_Notes')"
    )->fetchColumn();
};

try {
    file_put_contents($tempRoot . '/scripts/before.sql', 'INSERT INTO request_runs VALUES (1);');
    file_put_contents($tempRoot . '/scripts/later.sql', 'INSERT INTO request_runs VALUES (3);');
    file_put_contents(
        $tempRoot . RoleCutover::SCRIPT_PATH,
        '<?php $connection->exec("INSERT INTO request_runs (id) VALUES (2)");'
    );
    $steps = [
        ['versions' => ['7.8.0'], 'scripts' => ['/scripts/before.sql'], 'dbVersion' => '7.9.0'],
        ['versions' => ['7.9.0'], 'scripts' => [RoleCutover::SCRIPT_PATH], 'dbVersion' => '7.9.1'],
        ['versions' => ['7.9.1'], 'scripts' => ['/scripts/later.sql'], 'dbVersion' => '7.9.2'],
    ];
    file_put_contents($tempRoot . '/mysql/upgrade.json', json_encode($steps, JSON_THROW_ON_ERROR));
    file_put_contents($tempRoot . '/composer.json', json_encode(['version' => '7.9.2'], JSON_THROW_ON_ERROR));
    SystemURLs::init('', [], $tempRoot);
    $_SESSION = [];

    $db = $newDatabase();
    Assert::false(UpgradeService::upgradeDatabaseVersion(true));
    Assert::same(1, (int) $db->query('SELECT COUNT(*) FROM request_runs')->fetchColumn(), 'Scripts before the cutover still run');
    Assert::same('7.9.0', VersionUtils::getDBVersion());
    Assert::true(!empty($_SESSION['dbUpgradeHeld']), 'Automatic upgrade stops at the cutover');
    Assert::same(
        0,
        (int) $db->query('SELECT COUNT(*) FROM database_upgrade_progress WHERE script_path = ' . $db->quote(RoleCutover::SCRIPT_PATH))->fetchColumn(),
        'The held script is not marked started'
    );
    Assert::same(0, (int) $db->query('SELECT COUNT(*) FROM request_runs WHERE id = 2')->fetchColumn());

    Assert::true(UpgradeService::upgradeDatabaseVersion(false, true), 'The wizard runs the cutover and later scripts');
    Assert::same(3, (int) $db->query('SELECT COUNT(*) FROM request_runs')->fetchColumn());
    Assert::same('7.9.2', VersionUtils::getDBVersion(), 'A later release upgrades on the automatic path once the cutover has run');

    $later = $newDatabase('7.9.1');
    $_SESSION = [];
    Assert::true(UpgradeService::upgradeDatabaseVersion(true));
    Assert::true(empty($_SESSION['dbUpgradeHeld']));
    Assert::same('7.9.2', VersionUtils::getDBVersion());
    Assert::same(1, (int) $later->query('SELECT COUNT(*) FROM request_runs WHERE id = 3')->fetchColumn());

    SystemURLs::init('', [], APP_ROOT);
    VersionUtils::resetCache();
    $real = $newDatabase('7.9.0');
    $real->exec(
        'CREATE TABLE user_usr (
            usr_per_ID mediumint(9) unsigned NOT NULL,
            usr_UserName varchar(50) NOT NULL,
            usr_IsOwner tinyint(1) unsigned NOT NULL DEFAULT 0,
            usr_AddRecords tinyint(1) unsigned NOT NULL DEFAULT 0,
            usr_EditRecords tinyint(1) unsigned NOT NULL DEFAULT 0,
            usr_DeleteRecords tinyint(1) unsigned NOT NULL DEFAULT 0,
            usr_ManageGroups tinyint(1) unsigned NOT NULL DEFAULT 0,
            usr_Finance tinyint(1) unsigned NOT NULL DEFAULT 0,
            usr_ManageFundraisers tinyint(1) unsigned NOT NULL DEFAULT 0,
            usr_ManageMinistries tinyint(1) unsigned NOT NULL DEFAULT 0,
            usr_ManageMyMinistries tinyint(1) unsigned NOT NULL DEFAULT 0,
            usr_Notes tinyint(1) unsigned NOT NULL DEFAULT 0,
            usr_Admin tinyint(1) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (usr_per_ID)
        ) ENGINE=InnoDB'
    );
    $real->exec(
        'CREATE TABLE userconfig_ucfg (
            ucfg_per_id int NOT NULL,
            ucfg_id int NOT NULL,
            ucfg_name varchar(50) NOT NULL,
            ucfg_permission enum(\'FALSE\',\'TRUE\') NOT NULL DEFAULT \'FALSE\',
            PRIMARY KEY (ucfg_per_id, ucfg_id)
        ) ENGINE=InnoDB'
    );
    $real->exec(
        'CREATE TABLE person_per (
            per_ID int NOT NULL,
            per_FirstName varchar(50) NOT NULL,
            per_LastName varchar(50) NOT NULL,
            PRIMARY KEY (per_ID)
        ) ENGINE=InnoDB'
    );
    SQLUtils::sqlImport(APP_ROOT . '/mysql/upgrade/7.8.8-role-tables.sql', $real);
    $real->exec(
        'CREATE TABLE person_signin_psi (
            psi_ID int NOT NULL AUTO_INCREMENT,
            psi_CalendarToken varchar(64) DEFAULT NULL,
            PRIMARY KEY (psi_ID)
        ) ENGINE=InnoDB'
    );
    $real->exec('ALTER TABLE user_usr ADD COLUMN usr_PortalCalendarToken varchar(64) DEFAULT NULL');
    $real->exec(
        "INSERT INTO person_per (per_ID, per_FirstName, per_LastName) VALUES
            (1, 'Ada', 'Admin'), (2, 'Bea', 'Editor'), (3, 'Cam', 'Events'), (4, 'Dee', 'None')"
    );
    $real->exec(
        "INSERT INTO user_usr (usr_per_ID, usr_UserName, usr_Admin, usr_Finance, usr_AddRecords, usr_ManageMyMinistries) VALUES
            (1, 'ada', 1, 1, 0, 1),
            (2, 'bea', 0, 0, 1, 0),
            (3, 'cam', 0, 0, 0, 0),
            (4, 'dee', 0, 0, 0, 0)"
    );
    $real->exec(
        "INSERT INTO userconfig_ucfg (ucfg_per_id, ucfg_id, ucfg_name, ucfg_permission) VALUES
            (0, 0, 'bEmailMailto', 'TRUE'),
            (0, 10, 'bAddEvent', 'FALSE'),
            (2, 10, 'bAddEvent', 'FALSE'),
            (3, 0, 'bEmailMailto', 'FALSE'),
            (3, 10, 'bAddEvent', 'TRUE'),
            (4, 0, 'bEmailMailto', 'FALSE'),
            (4, 10, 'bAddEvent', 'FALSE')"
    );
    $real->exec("INSERT INTO role_rol (rol_Key, rol_Name, rol_Kind) VALUES ('places-manager', 'Manage places', 'builtin')");
    $real->exec(
        "INSERT INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedAt)
         SELECT 2, rol_ID, '2020-01-01 00:00:00' FROM role_rol WHERE rol_Key = 'places-manager'"
    );
    $_SESSION = [];

    Assert::false(UpgradeService::upgradeDatabaseVersion(true));
    Assert::true(!empty($_SESSION['dbUpgradeHeld']));
    Assert::same('7.9.0', VersionUtils::getDBVersion());
    Assert::same(10, $columnCount($real), 'Stopping before the cutover leaves the permission columns');

    Assert::exception(
        static fn () => UpgradeService::upgradeDatabaseVersion(false, true),
        RoleCutoverException::class,
    );
    Assert::same('7.9.0', VersionUtils::getDBVersion());
    Assert::same(10, $columnCount($real), 'A finish without this session\'s backup leaves the switches');
    Assert::same(
        0,
        (int) $real->query(
            'SELECT COUNT(*) FROM database_upgrade_progress WHERE status = \'started\' AND script_path = ' . $real->quote(RoleCutover::SCRIPT_PATH)
        )->fetchColumn()
    );

    $_SESSION[RoleCutover::SESSION_ID] = 'wizard-session';
    $_SESSION[RoleCutover::SESSION_BACKUP] = 'wizard-session';
    $_SESSION[RoleCutover::SESSION_OWNER] = 1;
    Assert::true(UpgradeService::upgradeDatabaseVersion(false, true));
    Assert::same('7.9.1', VersionUtils::getDBVersion());
    Assert::same(0, $columnCount($real));
    Assert::same(1, (int) $real->query('SELECT usr_IsOwner FROM user_usr WHERE usr_per_ID = 1')->fetchColumn());
    $bea = $real->prepare(
        'SELECT r.rol_Key FROM user_role_uro uro
         JOIN role_rol r ON r.rol_ID = uro.uro_rol_ID
         WHERE uro.uro_usr_ID = 2'
    );
    $bea->execute();
    Assert::contains('people.add', $bea->fetchAll(PDO::FETCH_COLUMN), 'A non-admin keeps the job their switch granted');

    // Column cleanup failed after the conversion committed: the checkpoint is gone and a column is left.
    $real->exec('ALTER TABLE user_usr ADD COLUMN usr_Admin tinyint(1) unsigned NOT NULL DEFAULT 0');
    $real->exec(
        'DELETE FROM database_upgrade_progress WHERE script_path = ' . $real->quote(RoleCutover::SCRIPT_PATH)
    );
    $real->exec("DELETE FROM version_ver WHERE ver_version = '7.9.1'");
    $real->exec(
        "INSERT INTO database_upgrade_progress (target_version, script_path, status, started_at) VALUES ('7.9.1', '/mysql/upgrade/7.9.1-portal-calendar-token-hash.sql', 'complete', NOW())"
        . " ON DUPLICATE KEY UPDATE status = 'complete'"
    );
    VersionUtils::resetCache();
    $_SESSION = [];
    Assert::true(UpgradeService::upgradeDatabaseVersion(true), 'A committed cutover finishes its cleanup on the automatic path');
    Assert::true(empty($_SESSION['dbUpgradeHeld']), 'A committed cutover is not held again');
    Assert::same(0, $columnCount($real), 'The cleanup retry drops the leftover permission column');
    Assert::same('7.9.1', VersionUtils::getDBVersion());
} finally {
    Propel::getServiceContainer()->closeConnections();
    foreach ($schemas as $schema) {
        $admin->exec("DROP DATABASE `$schema`");
    }
    foreach (glob($tempRoot . '/scripts/*') ?: [] as $file) {
        unlink($file);
    }
    foreach (glob($tempRoot . '/mysql/upgrade/*') ?: [] as $file) {
        unlink($file);
    }
    @rmdir($tempRoot . '/mysql/upgrade');
    @rmdir($tempRoot . '/mysql');
    @rmdir($tempRoot . '/scripts');
    foreach (glob($tempRoot . '/*') ?: [] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    @rmdir($tempRoot);
}
