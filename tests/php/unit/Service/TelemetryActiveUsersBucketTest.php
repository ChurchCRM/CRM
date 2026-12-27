<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\dto\ConfigItem;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Map\UserTableMap;
use ChurchCRM\Utils\VersionUtils;
use Propel\Runtime\Adapter\Pdo\SqliteAdapter;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Connection\ConnectionWrapper;
use Propel\Runtime\Connection\PdoConnection;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

putenv('CHURCHCRM_DISABLE_POSTHOG_TELEMETRY');
putenv('PHP_TEST_DISPOSABLE_DB');
(new \ReflectionProperty(TelemetryService::class, 'gitCheckoutOverride'))->setValue(null, false);
useFixturePluginRegistry(
    ['alpha-plugin', 'beta-plugin', 'gamma-plugin'],
    ['alpha-plugin', 'beta-plugin', 'custom-plugin']
);

foreach ([
    -1 => null,
    0 => '0',
    1 => '1',
    2 => '2-5',
    3 => '2-5',
    5 => '2-5',
    6 => '6+',
    7 => '6+',
    42 => '6+',
] as $count => $expectedBucket) {
    Assert::same($expectedBucket, TelemetryService::activeUsersBucketFromCount($count));
}

$container = Propel::getServiceContainer();
// SQLite compares TEXT timestamps lexicographically; match MySQL's Y-m-d H:i:s
// precision instead of PdoAdapter's default Y-m-d H:i:s.u so exact cutoffs match.
$container->setAdapter('default', new class extends SqliteAdapter {
    public function getTimestampFormatter(): string
    {
        return 'Y-m-d H:i:s';
    }
});
$manager = new ConnectionManagerSingle('default');
$manager->setConfiguration([
    'dsn' => 'sqlite::memory:',
    'user' => '',
    'password' => '',
]);
$container->setConnectionManager($manager);
$container->setDefaultDatasource('default');
$container->initDatabaseMaps(['default' => [UserTableMap::class]]);

$sqlite = Propel::getConnection('default');
$sqlite->exec(
    'CREATE TABLE user_usr (
        usr_per_ID INTEGER PRIMARY KEY,
        usr_UserName TEXT,
        usr_LoginCount INTEGER NOT NULL DEFAULT 0,
        usr_LastLogin TEXT NOT NULL DEFAULT "2000-01-01 00:00:00"
    )'
);

$sqlite->exec('CREATE TABLE config_cfg (cfg_name TEXT, cfg_value TEXT)');
$sqlite->exec('CREATE TABLE version_ver (ver_ID INTEGER, ver_version TEXT)');
$sqlite->exec("INSERT INTO version_ver VALUES (1, '" . VersionUtils::getInstalledVersion() . "')");

$configItem = static fn (string $value): object => new class($value) {
    public function __construct(private string $value) {}
    public function getValue(): string { return $this->value; }
    public function setValue(string $value): void { $this->value = $value; }
    public function getType(): string { return 'internal'; }
};

$configs = new \ReflectionProperty(SystemConfig::class, 'configs');
$currentVersion = VersionUtils::getInstalledVersion();
$configs->setValue(null, [
    'sLanguage' => $configItem('en_US'),
    'sTimeZone' => $configItem('America/Chicago'),
    'sTelemetryLevel' => $configItem(TelemetryService::LEVEL_DEFAULT),
    'sInstallDataProfile' => $configItem('production'),
    'sSystemID' => $configItem('church-guid'),
    'sTelemetryLifecycleVersion' => $configItem($currentVersion),
    'sTelemetryHeartbeatDate' => $configItem('2000-01-01'),
    'plugin.alpha-plugin.enabled' => new ConfigItem('plugin.alpha-plugin.enabled', 'boolean', '1'),
]);

$now = new \DateTimeImmutable('2026-11-30 12:00:00', new \DateTimeZone('America/Chicago'));
$insertUser = $sqlite->prepare(
    'INSERT INTO user_usr (usr_per_ID, usr_UserName, usr_LoginCount, usr_LastLogin) VALUES (?, ?, ?, ?)'
);

// Created but never signed in (usr_LoginCount = 0) and signed in >30 days ago: neither counts.
$insertUser->execute([101, 'never-signed-in-staff', 0, '2026-11-30 11:00:00']);
$insertUser->execute([102, 'stale-staff', 8, '2026-10-31 11:59:59']);
Assert::same('0', TelemetryService::activeUsersBucket($now));

// Exact 30-day cutoff in church wall-clock time counts as 1 active user.
$insertUser->execute([1, 'pastor-alice', 3, '2026-10-31 12:00:00']);
Assert::same('1', TelemetryService::activeUsersBucket($now));

// 2 through 5 distinct signed-in accounts map to '2-5'.
$insertUser->execute([2, 'secretary-bob', 1, '2026-11-15 09:30:00']);
Assert::same('2-5', TelemetryService::activeUsersBucket($now));
foreach ([3, 4, 5] as $id) {
    $insertUser->execute([$id, "staff-$id", 2, '2026-11-28 08:00:00']);
}
Assert::same('2-5', TelemetryService::activeUsersBucket($now));

// 6 or more distinct signed-in accounts map to '6+'.
$insertUser->execute([6, 'treasurer-frank', 12, '2026-11-29 18:45:00']);
Assert::same('6+', TelemetryService::activeUsersBucket($now));
$insertUser->execute([7, 'youth-grace', 4, '2026-11-30 07:15:00']);
Assert::same('6+', TelemetryService::activeUsersBucket($now));

// A heartbeat from an empty user table explicitly reports zero signed-in users.
$sqlite->exec('DELETE FROM user_usr');
SystemConfig::setValue('sTelemetryHeartbeatDate', '2000-01-01');
$idleBeats = [];
TelemetryService::syncLifecycle(static function (string $event, array $properties) use (&$idleBeats): bool {
    $idleBeats[] = ['event' => $event, 'properties' => $properties];

    return true;
});
Assert::same(['heartbeat'], array_column($idleBeats, 'event'));
Assert::same('0', $idleBeats[0]['properties']['active_users_bucket']);
Assert::same('0', $idleBeats[0]['properties']['user_accounts_bucket']);

foreach ([0 => '0', 1 => '1', 2 => '2-5', 5 => '2-5', 6 => '6-10', 10 => '6-10', 11 => '11-25', 25 => '11-25', 26 => '26+'] as $count => $bucket) {
    Assert::same($bucket, TelemetryService::userAccountsBucketFromCount($count));
}

// End-to-end syncLifecycle at Default tier: heartbeat carries the bucket and leaks no identities or exact count;
// lifecycle events (install_observed / upgrade_completed) do not carry active_users_bucket.
$recentLogin = (new \DateTimeImmutable('-5 days', new \DateTimeZone('America/Chicago')))->format('Y-m-d H:i:s');
foreach ([11 => 'pastor-jane', 12 => 'deacon-mark', 13 => 'clerk-ruth'] as $personId => $username) {
    $insertUser->execute([$personId, $username, 5, $recentLogin]);
}
// Accounts nobody has signed in to count as accounts, not as active users.
foreach ([14, 15, 16] as $personId) {
    $insertUser->execute([$personId, "unused-$personId", 0, $recentLogin]);
}
SystemConfig::setValue('sTelemetryLifecycleVersion', '');
SystemConfig::setValue('sTelemetryHeartbeatDate', '2000-01-01');

$sent = [];
TelemetryService::syncLifecycle(static function (string $event, array $properties) use (&$sent): bool {
    $sent[] = ['event' => $event, 'properties' => $properties];

    return true;
});

Assert::same(['install_observed', 'heartbeat'], array_column($sent, 'event'));
Assert::false(array_key_exists('active_users_bucket', $sent[0]['properties']));
Assert::same('default', $sent[0]['properties']['telemetry_level']);
Assert::same('default', $sent[1]['properties']['telemetry_level']);
Assert::same('2-5', $sent[1]['properties']['active_users_bucket']);
Assert::same('6-10', $sent[1]['properties']['user_accounts_bucket']);
Assert::false(array_key_exists('user_accounts_bucket', $sent[0]['properties']));

$serializedHeartbeat = json_encode($sent[1], JSON_THROW_ON_ERROR);
foreach (['pastor-jane', 'deacon-mark', 'clerk-ruth', 'active_users_count'] as $forbidden) {
    Assert::notContains($forbidden, $serializedHeartbeat);
}

// Unavailable database omits active_users_bucket without blocking the heartbeat.
// Only the user count fails: a lifecycle sync sends nothing unless config_cfg is readable.
$unavailable = new class($sqlite) extends PdoConnection {
    public function __construct(private readonly object $inner) {}
    public function getAttribute(int $attribute): string { return '8.4.5'; }
    public function prepare(string $statement, array $driverOptions = [])
    {
        if (str_contains($statement, 'config_cfg')) {
            return $this->inner->prepare($statement, $driverOptions);
        }

        throw new \RuntimeException('Database unavailable');
    }
};
$container->setConnection('default', new ConnectionWrapper($unavailable));
Assert::null(TelemetryService::activeUsersBucket($now));
SystemConfig::setValue('sTelemetryHeartbeatDate', '2000-01-01');
$fallbackBeats = [];
TelemetryService::syncLifecycle(static function (string $event, array $properties) use (&$fallbackBeats): bool {
    $fallbackBeats[] = ['event' => $event, 'properties' => $properties];

    return true;
});
Assert::count(1, $fallbackBeats);
Assert::same('heartbeat', $fallbackBeats[0]['event']);
Assert::same('default', $fallbackBeats[0]['properties']['telemetry_level']);
Assert::false(array_key_exists('active_users_bucket', $fallbackBeats[0]['properties']));
Assert::false(array_key_exists('user_accounts_bucket', $fallbackBeats[0]['properties']));

// Full tier reports 'full' on heartbeat so the fleet report can count the Full-level denominator.
SystemConfig::setValue('sTelemetryLevel', TelemetryService::LEVEL_FULL);
Assert::same('full', TelemetryService::heartbeatProperties($currentVersion)['telemetry_level']);

// Legacy/unrecognized level values normalize to 'default'.
SystemConfig::setValue('sTelemetryLevel', 'none');
Assert::same('default', TelemetryService::heartbeatProperties($currentVersion)['telemetry_level']);

// Plugin lists ride on the Monday heartbeat only.
$monday = new \DateTimeImmutable('2026-12-21 12:00:00', new \DateTimeZone('UTC'));
$tuesday = $monday->modify('+1 day');
Assert::false(array_key_exists('plugins_installed', TelemetryService::heartbeatProperties($currentVersion, $tuesday)));
$mondayBeat = TelemetryService::heartbeatProperties($currentVersion, $monday);
$installedIds = $mondayBeat['plugins_installed'];
sort($installedIds);
Assert::same(['alpha-plugin', 'beta-plugin'], $installedIds);
Assert::same(['alpha-plugin'], $mondayBeat['plugins_active']);
Assert::same(1, $mondayBeat['plugins_custom_count']);
