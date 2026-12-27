<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\Service\TelemetryService;
use ChurchCRM\Service\UpgradeService;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\SystemIdentity;
use ChurchCRM\Utils\VersionUtils;
use Monolog\Handler\TestHandler;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Connection\ConnectionWrapper;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

/** Runs a hook before each statement, to act as another request or a failing database. */
class HookedConnection extends ConnectionWrapper
{
    public static ?Closure $beforePrepare = null;

    public function prepare(string $statement, array $driverOptions = [])
    {
        if (self::$beforePrepare !== null) {
            (self::$beforePrepare)($statement);
        }

        return parent::prepare($statement, $driverOptions);
    }
}

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schemas = [];
$tempRoot = sys_get_temp_dir() . '/crm-upgrade-source-' . bin2hex(random_bytes(6));
mkdir($tempRoot . '/mysql', 0700, true);
mkdir($tempRoot . '/scripts');
symlink(APP_ROOT . '/locale', $tempRoot . '/locale');
symlink(APP_ROOT . '/vendor', $tempRoot . '/vendor');

(new ReflectionProperty(TelemetryService::class, 'gitCheckoutOverride'))->setValue(null, false);
(new ReflectionProperty(SystemIdentity::class, 'path'))->setValue(null, $tempRoot . '/SystemID.php');

foreach (['7.8.0', '7.8.1'] as $version) {
    file_put_contents($tempRoot . "/scripts/$version.sql", "INSERT INTO request_runs VALUES ('$version');");
}
$steps = [
    ['versions' => ['7.8.0'], 'scripts' => ['/scripts/7.8.0.sql'], 'dbVersion' => '7.8.1'],
    ['versions' => ['7.8.1'], 'scripts' => ['/scripts/7.8.1.sql'], 'dbVersion' => '7.8.2'],
];

$newDatabase = static function (string $marker) use ($dsn, $admin, $user, $password, &$schemas): PDO {
    $name = 'upgrade_source_' . bin2hex(random_bytes(6));
    $admin->exec("CREATE DATABASE `$name`");
    $schemas[] = $name;
    $db = new PDO($dsn . ';dbname=' . $name, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('CREATE TABLE version_ver (ver_ID INT AUTO_INCREMENT PRIMARY KEY, ver_version VARCHAR(50) UNIQUE, ver_update_start DATETIME, ver_update_end DATETIME)');
    $db->exec("CREATE TABLE config_cfg (cfg_name VARCHAR(50) NOT NULL DEFAULT '', cfg_value TEXT, PRIMARY KEY (cfg_name))");
    $db->exec('CREATE TABLE request_runs (version VARCHAR(50) PRIMARY KEY)');
    $db->exec("INSERT INTO version_ver (ver_version) VALUES ('7.8.0')");
    $insert = $db->prepare('INSERT INTO config_cfg VALUES (?, ?)');
    foreach (['sSystemID' => 'church-guid', 'sInstallDataProfile' => 'production', 'sTelemetryLifecycleVersion' => $marker, 'sTelemetryHeartbeatDate' => gmdate('Y-m-d')] as $key => $value) {
        $insert->execute([$key, $value]);
    }
    $container = Propel::getServiceContainer();
    $container->closeConnections();
    $container->setAdapterClass('default', 'mysql');
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['classname' => HookedConnection::class, 'dsn' => $dsn . ';dbname=' . $name, 'user' => $user, 'password' => $password]);
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    Propel::disableInstancePooling();
    require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';

    return $db;
};
$request = static function (string $installed) use ($tempRoot, $steps): void {
    $released = array_values(array_filter($steps, static fn (array $step): bool => version_compare($step['dbVersion'], $installed, '<=')));
    file_put_contents($tempRoot . '/mysql/upgrade.json', json_encode($released, JSON_THROW_ON_ERROR));
    file_put_contents($tempRoot . '/composer.json', json_encode(['version' => $installed], JSON_THROW_ON_ERROR));
    SystemURLs::init('', [], $tempRoot);
    VersionUtils::resetCache();
    SystemConfig::init(ConfigQuery::create()->find());
    $_SESSION = [];
};
// Lifecycle telemetry is off for test installs, so only this stubbed sync runs as a production install.
$sync = static function (bool $acknowledgeCompletion = true, ?Closure $whileSending = null): array {
    $environment = [];
    foreach (['PHP_TEST_DISPOSABLE_DB', 'CHURCHCRM_DISABLE_POSTHOG_TELEMETRY', 'CI', 'CONTINUOUS_INTEGRATION'] as $name) {
        $environment[$name] = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
        putenv($name);
        unset($_ENV[$name], $_SERVER[$name]);
    }
    $events = [];
    try {
        TelemetryService::syncLifecycle(static function (string $event, array $properties) use (&$events, $acknowledgeCompletion, $whileSending): bool {
            $events[$event] = $properties;
            if ($whileSending !== null) {
                $whileSending();
            }

            return $event !== 'upgrade_completed' || $acknowledgeCompletion;
        });
    } finally {
        foreach ($environment as $name => [$value, $env, $server]) {
            if ($value !== false) {
                putenv("$name=$value");
            }
            if ($env !== null) {
                $_ENV[$name] = $env;
            }
            if ($server !== null) {
                $_SERVER[$name] = $server;
            }
        }
    }

    return $events;
};
$stored = static fn (PDO $db, string $key): string|false => $db->query("SELECT cfg_value FROM config_cfg WHERE cfg_name = '$key'")->fetchColumn();
$source = static fn (PDO $db): string|false => $stored($db, 'sTelemetryUpgradeSource');

try {
    // One request: the record lands after SystemConfig loaded, and is still read and retired.
    $db = $newDatabase('7.5.0');
    $request('7.8.2');
    Assert::true(UpgradeService::upgradeDatabaseVersion(false));
    Assert::same('{"from":"7.8.0","to":"7.8.2"}', $source($db));
    Assert::same('7.8.0', $sync()['upgrade_completed']['from_version']);
    Assert::false($source($db), 'The acknowledged record is retired from the database');
    Assert::same('7.8.2', $stored($db, 'sTelemetryLifecycleVersion'));

    // Several requests: the first request's source survives the later ones.
    $db = $newDatabase('7.5.0');
    $request('7.8.2');
    Assert::false(UpgradeService::upgradeDatabaseVersion(true));
    Assert::same('7.8.1', VersionUtils::getDBVersion());
    $request('7.8.2');
    Assert::true(UpgradeService::upgradeDatabaseVersion(true));
    Assert::same('{"from":"7.8.0","to":"7.8.2"}', $source($db));
    Assert::same('7.8.0', $sync()['upgrade_completed']['from_version']);
    Assert::false($source($db));

    // A failed acknowledgment keeps the record and the marker; the retry reports it and retires it.
    // A second target before any acknowledgment replaces the first target's source.
    $db = $newDatabase('7.5.0');
    $request('7.8.1');
    Assert::true(UpgradeService::upgradeDatabaseVersion(false));
    Assert::same('7.8.0', $sync(false)['upgrade_completed']['from_version']);
    Assert::same('{"from":"7.8.0","to":"7.8.1"}', $source($db));
    Assert::same('7.5.0', $stored($db, 'sTelemetryLifecycleVersion'));
    $request('7.8.2');
    Assert::true(UpgradeService::upgradeDatabaseVersion(false));
    Assert::same('{"from":"7.8.1","to":"7.8.2"}', $source($db));
    $request('7.8.2');
    Assert::same('7.8.1', $sync(false)['upgrade_completed']['from_version']);
    Assert::same('{"from":"7.8.1","to":"7.8.2"}', $source($db));
    $request('7.8.2');
    Assert::same('7.8.1', $sync()['upgrade_completed']['from_version']);
    Assert::false($source($db));
    Assert::same('7.8.2', $stored($db, 'sTelemetryLifecycleVersion'));

    // A request that stopped after writing the marker leaves the record; the next sync retires it without a second report.
    $db = $newDatabase('7.8.2');
    $db->exec("INSERT INTO config_cfg VALUES ('sTelemetryUpgradeSource', '{\"from\":\"7.8.0\",\"to\":\"7.8.2\"}')");
    $db->exec("UPDATE config_cfg SET cfg_value = '2000-01-01' WHERE cfg_name = 'sTelemetryHeartbeatDate'");
    $request('7.8.2');
    Assert::same(['heartbeat'], array_keys($sync()));
    Assert::false($source($db));

    // An upgrade records a newer source after sync read the old one: retirement leaves it.
    $db = $newDatabase('7.5.0');
    $db->exec("INSERT INTO config_cfg VALUES ('sTelemetryUpgradeSource', '{\"from\":\"7.8.0\",\"to\":\"7.8.2\"}')");
    $db->exec("UPDATE version_ver SET ver_version = '7.8.2'");
    $request('7.8.2');
    $sync(true, static function () use ($db): void {
        $db->exec("UPDATE config_cfg SET cfg_value = '{\"from\":\"7.8.2\",\"to\":\"7.8.3\"}' WHERE cfg_name = 'sTelemetryUpgradeSource'");
    });
    Assert::same('{"from":"7.8.2","to":"7.8.3"}', $source($db));

    // Another process replaced the record after this one loaded the row into Propel's pool.
    $db = $newDatabase('7.5.0');
    $db->exec("INSERT INTO config_cfg VALUES ('sTelemetryUpgradeSource', '{\"from\":\"7.8.0\",\"to\":\"7.8.1\"}')");
    $request('7.8.2');
    Propel::enableInstancePooling();
    ConfigQuery::create()->findOneByName('sTelemetryUpgradeSource');
    $db->exec("UPDATE config_cfg SET cfg_value = '{\"from\":\"7.8.1\",\"to\":\"7.8.2\"}' WHERE cfg_name = 'sTelemetryUpgradeSource'");
    TelemetryService::recordUpgradeSource('7.8.0', '7.8.1');
    Assert::same('{"from":"7.8.0","to":"7.8.1"}', $source($db));
    Propel::disableInstancePooling();

    // A sync retires the previous record between the writer's read and its update.
    $db = $newDatabase('7.5.0');
    $db->exec("INSERT INTO config_cfg VALUES ('sTelemetryUpgradeSource', '{\"from\":\"7.7.0\",\"to\":\"7.8.0\"}')");
    $request('7.8.2');
    HookedConnection::$beforePrepare = static function (string $sql) use ($db): void {
        if (str_starts_with($sql, 'UPDATE') && str_contains($sql, 'config_cfg')) {
            $db->exec("DELETE FROM config_cfg WHERE cfg_name = 'sTelemetryUpgradeSource'");
        }
    };
    TelemetryService::recordUpgradeSource('7.8.0', '7.8.2');
    HookedConnection::$beforePrepare = null;
    Assert::same('{"from":"7.8.0","to":"7.8.2"}', $source($db));

    // A failed read reports nothing and keeps the marker and the record, so the next sync sends the real source.
    $db->exec("UPDATE version_ver SET ver_version = '7.8.2'");
    HookedConnection::$beforePrepare = static function (string $sql): void {
        if (str_starts_with($sql, 'SELECT') && str_contains($sql, 'config_cfg')) {
            throw new RuntimeException('Read failed');
        }
    };
    Assert::same([], $sync());
    HookedConnection::$beforePrepare = null;
    Assert::same('7.5.0', $stored($db, 'sTelemetryLifecycleVersion'));
    Assert::same('7.8.0', $sync()['upgrade_completed']['from_version']);
    Assert::false($source($db));

    // While the database waits for its upgrade, only the heartbeat goes out; completion is reported afterwards, once.
    foreach (['7.5.0', ''] as $marker) {
        $db = $newDatabase($marker);
        $db->exec("UPDATE config_cfg SET cfg_value = '2000-01-01' WHERE cfg_name = 'sTelemetryHeartbeatDate'");
        $request('7.8.2');
        Assert::same(['heartbeat'], array_keys($sync()));
        Assert::same($marker, $stored($db, 'sTelemetryLifecycleVersion'));
        Assert::true(UpgradeService::upgradeDatabaseVersion(false));
        Assert::same('7.8.0', $sync()['upgrade_completed']['from_version']);
        Assert::same('7.8.2', $stored($db, 'sTelemetryLifecycleVersion'));
    }

    // A request still on the older release leaves the record of the upgrade that is replacing it.
    $db = $newDatabase('7.8.1');
    $db->exec("INSERT INTO config_cfg VALUES ('sTelemetryUpgradeSource', '{\"from\":\"7.8.1\",\"to\":\"7.8.2\"}')");
    $db->exec("UPDATE config_cfg SET cfg_value = '2000-01-01' WHERE cfg_name = 'sTelemetryHeartbeatDate'");
    $request('7.8.1');
    Assert::same(['heartbeat'], array_keys($sync()));
    Assert::same('{"from":"7.8.1","to":"7.8.2"}', $source($db));

    // An unrecorded source does not stop the upgrade, and its warning reaches telemetry.
    $db = $newDatabase('7.5.0');
    $request('7.8.2');
    $log = new TestHandler();
    LoggerUtils::getAppLogger()->pushHandler($log);
    HookedConnection::$beforePrepare = static function (string $sql): void {
        if (str_starts_with($sql, 'INSERT') && str_contains($sql, 'config_cfg')) {
            throw new RuntimeException('Write failed');
        }
    };
    Assert::true(UpgradeService::upgradeDatabaseVersion(false));
    HookedConnection::$beforePrepare = null;
    $warnings = array_values(array_filter($log->getRecords(), static fn ($record): bool => str_starts_with($record->message, 'Unable to record pre-upgrade DB version')));
    Assert::count(1, $warnings);
    Assert::false(array_key_exists('telemetry', $warnings[0]->context));

    // upgrade_failed carries a SQL failure in full, so its log records opt out.
    $db = $newDatabase('7.5.0');
    $request('7.8.2');
    file_put_contents($tempRoot . '/scripts/bad.sql', 'SELECT missing_upgrade_column;');
    file_put_contents($tempRoot . '/mysql/upgrade.json', json_encode([['versions' => ['7.8.0'], 'scripts' => ['/scripts/bad.sql'], 'dbVersion' => '7.8.2']], JSON_THROW_ON_ERROR));
    $log->clear();
    Assert::exception(static fn (): bool => UpgradeService::upgradeDatabaseVersion(false), Throwable::class);
    $errors = array_filter($log->getRecords(), static fn ($record): bool => str_starts_with($record->message, 'Failure executing upgrade') || str_starts_with($record->message, 'Database upgrade failed'));
    Assert::count(2, $errors);
    foreach ($errors as $record) {
        Assert::false($record->context['telemetry']);
    }

    // No event carries a PHP script's error, so exactly one log record does.
    $db = $newDatabase('7.5.0');
    $request('7.8.2');
    file_put_contents($tempRoot . '/scripts/bad.php', "<?php throw new RuntimeException('Script failed');");
    file_put_contents($tempRoot . '/mysql/upgrade.json', json_encode([['versions' => ['7.8.0'], 'scripts' => ['/scripts/bad.php'], 'dbVersion' => '7.8.2']], JSON_THROW_ON_ERROR));
    $log->clear();
    Assert::exception(static fn (): bool => UpgradeService::upgradeDatabaseVersion(false), RuntimeException::class, 'Script failed');
    $sent = array_values(array_filter($log->getRecords(), static fn ($record): bool => $record->level->name === 'Error' && ($record->context['telemetry'] ?? true)));
    Assert::same(['Database upgrade failed'], array_column(array_map(static fn ($record): array => $record->toArray(), $sent), 'message'));
    Assert::same('Script failed', $sent[0]->context['exception']->getMessage());

    // Without a record for this target, upgrade_completed reports the lifecycle marker. Older releases stored a bare version under another key.
    $db = $newDatabase('7.5.0');
    $db->exec("INSERT INTO config_cfg VALUES ('sTelemetryUpgradeFromVersion', '7.6.0')");
    $db->exec("UPDATE version_ver SET ver_version = '7.8.2'");
    $request('7.8.2');
    Assert::same('7.5.0', $sync()['upgrade_completed']['from_version']);
    Assert::false($source($db));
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
