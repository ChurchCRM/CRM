<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\LegacyZeroDateRepair;
use ChurchCRM\Service\UpgradeService;
use ChurchCRM\Utils\SQLImportException;
use ChurchCRM\Utils\VersionUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$root = APP_ROOT;
$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
echo 'Engine: ' . $admin->query('SELECT VERSION()')->fetchColumn() . "\n";
$schemas = [];
$tempRoot = sys_get_temp_dir() . '/crm-upgrade-batches-' . bin2hex(random_bytes(6));
mkdir($tempRoot . '/mysql', 0700, true);
mkdir($tempRoot . '/scripts');
symlink($root . '/locale', $tempRoot . '/locale');
symlink($root . '/vendor', $tempRoot . '/vendor');
file_put_contents($tempRoot . '/composer.json', '{"version":"7.8.1"}');
SystemURLs::init('', [], $root);
SystemConfig::init();
$newDatabase = static function () use ($dsn, $admin, $user, $password, &$schemas): PDO {
    $name = 'upgrade_test_' . bin2hex(random_bytes(6));
    $admin->exec("CREATE DATABASE `$name`");
    $schemas[] = $name;
    $db = new PDO($dsn . ';dbname=' . $name, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('CREATE TABLE version_ver (ver_ID INT AUTO_INCREMENT PRIMARY KEY, ver_version VARCHAR(50) UNIQUE, ver_update_start DATETIME, ver_update_end DATETIME)');
    $db->exec('CREATE TABLE request_runs (id INT PRIMARY KEY)');
    $db->exec("INSERT INTO version_ver (ver_version) VALUES ('7.8.0')");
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
$manifest = static function (array $steps, string $installed = '7.8.1') use ($tempRoot): void {
    file_put_contents($tempRoot . '/mysql/upgrade.json', json_encode($steps, JSON_THROW_ON_ERROR));
    file_put_contents($tempRoot . '/composer.json', json_encode(['version' => $installed], JSON_THROW_ON_ERROR));
    SystemURLs::init('', [], $tempRoot);
    $_SESSION = [];
};

try {
    $scripts = [];
    for ($i = 0; $i < 30; $i++) {
        $path = '/scripts/' . $i . ($i === 1 ? '.php' : '.sql');
        file_put_contents($tempRoot . $path, $i === 1 ? '<?php $connection->exec("INSERT INTO request_runs VALUES (1)");' : "INSERT INTO request_runs VALUES ($i);");
        $scripts[] = $path;
    }
    $steps = [
        ['versions' => ['7.8.0'], 'scripts' => array_slice($scripts, 0, 3), 'dbVersion' => '7.8.1'],
        ['versions' => ['7.8.1'], 'scripts' => array_slice($scripts, 3), 'dbVersion' => '7.8.2'],
    ];
    $db = $newDatabase();
    $manifest($steps, '7.8.2');
    for ($i = 0; $i < 30; $i++) {
        $done = UpgradeService::upgradeDatabaseVersion(true);
        Assert::true((int) $db->query('SELECT COUNT(*) FROM request_runs')->fetchColumn() === $i + 1, "Request $i executes exactly one SQL or PHP file");
        Assert::true($done === ($i === 29), 'Completion is reported only after the last file');
        Assert::true(VersionUtils::getDBVersion() === ($i < 2 ? '7.8.0' : ($i < 29 ? '7.8.1' : '7.8.2')), 'Version advances only after a whole step');
        if (!$done) {
            Assert::true(empty($_SESSION['dbUpgradeJustRan']), 'Partial progress is not marked as a completed upgrade');
        }
    }
    Assert::true(UpgradeService::upgradeDatabaseVersion(true), 'A completed upgrade is a no-op');

    $db = $newDatabase();
    $manifest($steps, '7.8.2');
    Assert::true(UpgradeService::upgradeDatabaseVersion(), 'Synchronous callers still complete all files');
    Assert::true((int) $db->query('SELECT COUNT(*) FROM request_runs')->fetchColumn() === 30, 'Synchronous upgrade runs the full path');

    $db = $newDatabase();
    $manifest([['versions' => ['7.8.0'], 'scripts' => ['/scripts/check-dates.php'], 'dbVersion' => '7.8.1']]);
    $db->exec('CREATE TABLE events_event (event_id INT PRIMARY KEY, event_start DATETIME NOT NULL, event_end DATETIME NOT NULL) ENGINE=MyISAM');
    $db->exec('CREATE TABLE family_fam (fam_ID INT PRIMARY KEY, fam_WeddingDate DATE, fam_DateEntered DATETIME NOT NULL) ENGINE=InnoDB');
    $db->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
    $db->exec("INSERT INTO events_event VALUES
        (1, '2007-00-00 00:00:00', '0000-00-00 00:00:00'),
        (2, '2007-01-07 10:30:00', '2007-01-07 11:30:00')");
    $db->exec("INSERT INTO family_fam VALUES (1, '2007-01-00', '0000-00-00 00:00:00')");
    $connection = Propel::getConnection();
    $connection->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE'");
    file_put_contents($tempRoot . '/scripts/check-dates.php', <<<'PHP'
        <?php
        \Tester\Assert::same(
            [[null, null], ['2007-01-07 10:30:00', '2007-01-07 11:30:00']],
            $connection->query('SELECT event_start, event_end FROM events_event ORDER BY event_id')->fetchAll(\PDO::FETCH_NUM)
        );
        \Tester\Assert::same(
            [null, null],
            $connection->query('SELECT fam_WeddingDate, fam_DateEntered FROM family_fam')->fetch(\PDO::FETCH_NUM)
        );
        PHP);
    Assert::true(UpgradeService::upgradeDatabaseVersion(), 'Zero dates are repaired before the first script');
    $sqlMode = $connection->query('SELECT @@SESSION.sql_mode')->fetchColumn();
    Assert::contains('STRICT_ALL_TABLES', $sqlMode);
    Assert::contains('NO_ZERO_DATE', $sqlMode);
    Assert::contains('NO_ZERO_IN_DATE', $sqlMode);
    LegacyZeroDateRepair::run($connection);
    Assert::same([null, null], $db->query('SELECT event_start, event_end FROM events_event WHERE event_id = 1')->fetch(PDO::FETCH_NUM));

    $db = $newDatabase();
    $manifest([['versions' => ['7.8.0'], 'scripts' => ['/scripts/fail.sql'], 'dbVersion' => '7.8.1']]);
    file_put_contents($tempRoot . '/scripts/fail.sql', 'INSERT INTO request_runs VALUES (77); SELECT missing_upgrade_column;');
    Assert::exception(static fn (): bool => UpgradeService::upgradeDatabaseVersion(true), SQLImportException::class);
    Assert::same('7.8.0', VersionUtils::getDBVersion(), 'Interrupted file keeps the version');
    $_SESSION = [];
    $error = Assert::exception(static fn (): bool => UpgradeService::upgradeDatabaseVersion(true), RuntimeException::class);
    Assert::contains('/scripts/fail.sql', $error->getMessage());
    Assert::same(1, (int) $db->query('SELECT COUNT(*) FROM request_runs')->fetchColumn(), 'Partial DML executes once');

    $db = $newDatabase();
    file_put_contents(
        $tempRoot . '/scripts/observe_provenance.sql',
        "CREATE TABLE observed_sources (cfg_value TEXT);\nINSERT INTO observed_sources (cfg_value) SELECT cfg_value FROM config_cfg WHERE cfg_name = 'sTelemetryUpgradeFromVersion';\n",
    );
    $manifest([['versions' => ['7.8.0'], 'scripts' => ['/scripts/observe_provenance.sql'], 'dbVersion' => '7.8.1']]);
    $db->exec("CREATE TABLE config_cfg (cfg_name VARCHAR(50) NOT NULL DEFAULT '', cfg_value TEXT, PRIMARY KEY (cfg_name))");
    $upgradeSource = static fn () => $db->query("SELECT cfg_value FROM config_cfg WHERE cfg_name = 'sTelemetryUpgradeFromVersion'")->fetchColumn();
    $lockName = 'churchcrm-rebuild-' . sha1((string) $db->query('SELECT DATABASE()')->fetchColumn());
    $db->query("SELECT GET_LOCK('$lockName', 0)");
    try {
        Assert::exception(static fn (): bool => UpgradeService::upgradeDatabaseVersion(true), RuntimeException::class, code: 409);
    } finally {
        $db->query("SELECT RELEASE_LOCK('$lockName')");
    }
    Assert::false($upgradeSource(), 'A rejected request records no upgrade source');
    Assert::true(UpgradeService::upgradeDatabaseVersion(true), 'Busy requests do not create a started checkpoint');
    Assert::same('7.8.0', $db->query('SELECT cfg_value FROM observed_sources LIMIT 1')->fetchColumn(), 'The telemetry source is present when the first upgrade script runs');
    Assert::same('7.8.0', $upgradeSource(), 'The source is the version before the scripts ran');

} finally {
    Propel::getServiceContainer()->closeConnections();
    foreach ($schemas as $schema) {
        $admin->exec("DROP DATABASE `$schema`");
    }
    unlink($tempRoot . '/locale');
    unlink($tempRoot . '/vendor');
    foreach (glob($tempRoot . '/scripts/*') as $file) { unlink($file); }
    foreach (glob($tempRoot . '/mysql/*') as $file) { unlink($file); }
    rmdir($tempRoot . '/scripts');
    rmdir($tempRoot . '/mysql');
    foreach (glob($tempRoot . '/*') as $file) { unlink($file); }
    rmdir($tempRoot);
}
