<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\SystemIdentity;
use ChurchCRM\Utils\VersionUtils;
use Monolog\Handler\TestHandler;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Connection\ConnectionWrapper;
use Propel\Runtime\Propel;
use Closure;
use PDO;
use ReflectionProperty;
use RuntimeException;
use Tester\Assert;
use Throwable;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

function curl_init(string $url): object { return new \stdClass(); }
function curl_setopt_array(object $handle, array $options): bool
{
    $GLOBALS['payloads'][] = json_decode($options[CURLOPT_POSTFIELDS], true, 512, JSON_THROW_ON_ERROR);
    return true;
}
function curl_exec(object $handle): string { return 'Ok'; }
function curl_getinfo(object $handle, int $option): int { return 200; }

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

foreach (['PHP_TEST_DISPOSABLE_DB', 'CHURCHCRM_DISABLE_POSTHOG_TELEMETRY', 'CI', 'CONTINUOUS_INTEGRATION'] as $name) {
    putenv($name);
    unset($_ENV[$name], $_SERVER[$name]);
}

foreach (['7.8.0', '7.8.1'] as $version) {
    file_put_contents($tempRoot . "/scripts/$version.sql", "INSERT INTO request_runs VALUES ('$version');");
}
$steps = [
    ['versions' => ['7.8.0'], 'scripts' => ['/scripts/7.8.0.sql'], 'dbVersion' => '7.8.1'],
    ['versions' => ['7.8.1'], 'scripts' => ['/scripts/7.8.1.sql'], 'dbVersion' => '7.8.2'],
];

$newDatabase = static function () use ($dsn, $admin, $user, $password, $tempRoot, &$schemas): void {
    $name = 'upgrade_source_' . bin2hex(random_bytes(6));
    $admin->exec("CREATE DATABASE `$name`");
    $schemas[] = $name;
    $db = new PDO($dsn . ';dbname=' . $name, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('CREATE TABLE version_ver (ver_ID INT AUTO_INCREMENT PRIMARY KEY, ver_version VARCHAR(50) UNIQUE, ver_update_start DATETIME, ver_update_end DATETIME)');
    $db->exec("CREATE TABLE config_cfg (cfg_name VARCHAR(50) NOT NULL DEFAULT '', cfg_value TEXT, PRIMARY KEY (cfg_name))");
    $db->exec('CREATE TABLE request_runs (version VARCHAR(50) PRIMARY KEY)');
    $db->exec("INSERT INTO version_ver (ver_version) VALUES ('7.8.0')");
    $insert = $db->prepare('INSERT INTO config_cfg VALUES (?, ?)');
    foreach (['sSystemID' => 'church-guid', 'sInstallDataProfile' => 'production'] as $key => $value) {
        $insert->execute([$key, $value]);
    }
    $container = Propel::getServiceContainer();
    $container->closeConnections();
    $container->setAdapterClass('default', 'mysql');
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $name, 'user' => $user, 'password' => $password]);
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    Propel::disableInstancePooling();
    require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';

    (new ReflectionProperty(TelemetryService::class, 'logDedupeDirectory'))->setValue(null, $tempRoot . '/markers-' . $name);
    $GLOBALS['payloads'] = [];
    $_SESSION = [];
};
$request = static function (string $installed) use ($tempRoot, $steps): void {
    $released = array_values(array_filter($steps, static fn (array $step): bool => version_compare($step['dbVersion'], $installed, '<=')));
    file_put_contents($tempRoot . '/mysql/upgrade.json', json_encode($released, JSON_THROW_ON_ERROR));
    file_put_contents($tempRoot . '/composer.json', json_encode(['version' => $installed], JSON_THROW_ON_ERROR));
    SystemURLs::init('', [], $tempRoot);
    VersionUtils::resetCache();
    SystemConfig::init(ConfigQuery::create()->find());
};
$upgrades = static fn (): array => array_values(array_map(
    static fn (array $payload): array => [$payload['event'], $payload['properties']['from_version'], $payload['properties']['to_version']],
    array_filter($GLOBALS['payloads'], static fn (array $payload): bool => str_starts_with($payload['event'], 'upgrade_'))
));

try {
    // One start and one completion, from the version the install left to the one it reached, in one request or several.
    foreach ([false, true] as $oneScriptPerRequest) {
        $newDatabase();
        $request('7.8.2');
        while (!UpgradeService::upgradeDatabaseVersion($oneScriptPerRequest)) {
            $request('7.8.2');
        }
        Assert::same([['upgrade_started', '7.8.0', '7.8.2'], ['upgrade_completed', '7.8.0', '7.8.2']], $upgrades());
        Assert::false(isset($_SESSION['dbUpgradeFrom']));

        // The next requests have nothing to report.
        $request('7.8.2');
        Assert::true(UpgradeService::upgradeDatabaseVersion($oneScriptPerRequest));
        Assert::count(2, $upgrades());
    }

    $log = new TestHandler();
    LoggerUtils::getAppLogger()->pushHandler($log);

    // upgrade_failed carries a SQL failure in full, so its log records opt out.
    $newDatabase();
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
    Assert::same([['upgrade_started', '7.8.0', '7.8.2'], ['upgrade_failed', '7.8.0', '7.8.2']], $upgrades());
    $failure = $GLOBALS['payloads'][array_key_last($GLOBALS['payloads'])]['properties'];
    Assert::same('sql_error', $failure['failure_reason']);

    // No event carries a PHP script's error, so exactly one log record does.
    $newDatabase();
    $request('7.8.2');
    file_put_contents($tempRoot . '/scripts/bad.php', "<?php throw new RuntimeException('Script failed');");
    file_put_contents($tempRoot . '/mysql/upgrade.json', json_encode([['versions' => ['7.8.0'], 'scripts' => ['/scripts/bad.php'], 'dbVersion' => '7.8.2']], JSON_THROW_ON_ERROR));
    $log->clear();
    Assert::exception(static fn (): bool => UpgradeService::upgradeDatabaseVersion(false), RuntimeException::class, 'Script failed');
    $sent = array_values(array_filter($log->getRecords(), static fn ($record): bool => $record->level->name === 'Error' && ($record->context['telemetry'] ?? true)));
    Assert::same(['Database upgrade failed'], array_column(array_map(static fn ($record): array => $record->toArray(), $sent), 'message'));
    Assert::same('Script failed', $sent[0]->context['exception']->getMessage());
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
    foreach (glob($tempRoot . '/markers-*') as $dir) { array_map(unlink(...), glob($dir . '/*')); rmdir($dir); }
    foreach (glob($tempRoot . '/*') as $file) { unlink($file); }
    rmdir($tempRoot);
}
