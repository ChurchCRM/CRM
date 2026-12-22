<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\VersionUtils;
use Propel\Runtime\Connection\PdoConnection;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

putenv('CHURCHCRM_DISABLE_POSTHOG_TELEMETRY');
putenv('PHP_TEST_DISPOSABLE_DB');
(new \ReflectionProperty(TelemetryService::class, 'gitCheckoutOverride'))->setValue(null, false);
$cacheDir = new \ReflectionProperty(TelemetryService::class, 'logDedupeDirectory');
$resetCache = static function () use ($cacheDir): void {
    $cacheDir->setValue(null, sys_get_temp_dir() . '/crm-size-buckets-test-' . bin2hex(random_bytes(6)));
};
$resetCache();
SystemURLs::init('', [], APP_ROOT);

foreach ([
    -5 => '0',
    0 => '0',
    1 => '1-50',
    50 => '1-50',
    51 => '51-200',
    200 => '51-200',
    201 => '201-500',
    500 => '201-500',
    501 => '501-1000',
    1000 => '501-1000',
    1001 => '1001-5000',
    5000 => '1001-5000',
    5001 => '5000+',
    12000 => '5000+',
] as $count => $expectedBucket) {
    Assert::same($expectedBucket, TelemetryService::sizeBucketFromCount($count));
}

$sqlite = new PdoConnection('sqlite::memory:');
$sqlite->exec('CREATE TABLE person_per (per_ID INTEGER PRIMARY KEY, per_FirstName TEXT)');
$sqlite->exec('CREATE TABLE family_fam (fam_ID INTEGER PRIMARY KEY, fam_Name TEXT)');

$container = Propel::getServiceContainer();
$container->setDefaultDatasource('default');
$container->setAdapterClass('default', 'sqlite');
$container->setConnection('default', $sqlite);
require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';

$configItem = static fn (string $value) => new class($value) {
    public function __construct(private string $value) {}
    public function getValue(): string { return $this->value; }
    public function setValue(string $value): void { $this->value = $value; }
    public function getType(): string { return 'internal'; }
};

$currentVersion = VersionUtils::getInstalledVersion();
$configs = new \ReflectionProperty(SystemConfig::class, 'configs');
$configs->setValue(null, [
    'sLanguage' => $configItem('en_US'),
    'sTimeZone' => $configItem('America/Chicago'),
    'sTelemetryLevel' => $configItem(TelemetryService::LEVEL_DEFAULT),
    'sInstallDataProfile' => $configItem('production'),
    'sSystemID' => $configItem('church-guid'),
    'sTelemetryLifecycleVersion' => $configItem(''),
    'sTelemetryUpgradeFromVersion' => $configItem(''),
    'sTelemetryHeartbeatDate' => $configItem('2000-01-01'),
]);

// Empty tables report '0' for both buckets.
$emptyEvent = TelemetryService::buildLifecycleEvent(TelemetryService::LEVEL_DEFAULT, 'church-guid', '', $currentVersion);
Assert::same('0', $emptyEvent['properties']['people_bucket']);
Assert::same('0', $emptyEvent['properties']['families_bucket']);

// Populated tables report bucket labels only, with no exact counts or record data.
$resetCache();
$insertPerson = $sqlite->prepare('INSERT INTO person_per (per_ID, per_FirstName) VALUES (?, ?)');
for ($i = 1; $i <= 51; $i++) {
    $insertPerson->execute([$i, 'Member-' . $i]);
}
$insertFamily = $sqlite->prepare('INSERT INTO family_fam (fam_ID, fam_Name) VALUES (?, ?)');
for ($i = 1; $i <= 12; $i++) {
    $insertFamily->execute([$i, 'Household-' . $i]);
}

$sent = [];
TelemetryService::syncLifecycle(static function (string $event, array $properties) use (&$sent): bool {
    $sent[] = ['event' => $event, 'properties' => $properties];

    return true;
});

Assert::same(['install_observed', 'heartbeat'], array_column($sent, 'event'));
foreach ($sent as $entry) {
    Assert::same('51-200', $entry['properties']['people_bucket']);
    Assert::same('1-50', $entry['properties']['families_bucket']);
    $json = json_encode($entry, JSON_THROW_ON_ERROR);
    foreach (['Member-1', 'Household-1', 'people_count', 'families_count'] as $forbidden) {
        Assert::notContains($forbidden, $json);
    }
}

// Repeated heartbeat attempts on the same UTC day reuse the cached buckets without re-querying.
$resetCache();
$countingConnection = new class($sqlite) extends PdoConnection {
    public int $countQueries = 0;
    public function __construct(private PdoConnection $inner) {}
    public function getAttribute(int $attribute): mixed { return $this->inner->getAttribute($attribute); }
    public function prepare(string $statement, array $driverOptions = [])
    {
        if (str_contains($statement, 'COUNT(') && (str_contains($statement, 'person_per') || str_contains($statement, 'family_fam'))) {
            $this->countQueries++;
        }

        return $this->inner->prepare($statement, $driverOptions);
    }
    public function query(string $statement, ?int $fetchMode = null, mixed ...$fetchModeArgs)
    {
        if (str_contains($statement, 'COUNT(') && (str_contains($statement, 'person_per') || str_contains($statement, 'family_fam'))) {
            $this->countQueries++;
        }

        return $this->inner->query($statement);
    }
};
$container->setConnection('default', $countingConnection);
SystemConfig::setValue('sTelemetryHeartbeatDate', '2000-01-01');
TelemetryService::syncLifecycle(static fn (): bool => false);
Assert::same(2, $countingConnection->countQueries);
Assert::same('2000-01-01', SystemConfig::getValue('sTelemetryHeartbeatDate'));
TelemetryService::syncLifecycle(static fn (): bool => false);
Assert::same(2, $countingConnection->countQueries);

// Unavailable database omits both bucket properties cleanly without blocking telemetry.
$resetCache();
$unavailable = new class extends PdoConnection {
    public function __construct() {}
    public function getAttribute(int $attribute): string { return '8.4.5'; }
    public function query(string $statement, ?int $fetchMode = null, mixed ...$fetchModeArgs)
    {
        throw new \RuntimeException('Database unavailable');
    }
    public function prepare(string $statement, array $driverOptions = [])
    {
        throw new \RuntimeException('Database unavailable');
    }
};
$container->setConnection('default', $unavailable);
$fallbackEvent = TelemetryService::buildLifecycleEvent(TelemetryService::LEVEL_DEFAULT, 'church-guid', '', $currentVersion);
Assert::false(array_key_exists('people_bucket', $fallbackEvent['properties']));
Assert::false(array_key_exists('families_bucket', $fallbackEvent['properties']));
$fallbackHeartbeat = TelemetryService::heartbeatProperties($currentVersion);
Assert::false(array_key_exists('people_bucket', $fallbackHeartbeat));
Assert::false(array_key_exists('families_bucket', $fallbackHeartbeat));
