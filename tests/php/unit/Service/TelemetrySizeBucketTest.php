<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\VersionUtils;
use Propel\Runtime\Connection\ConnectionWrapper;
use Propel\Runtime\Connection\PdoConnection;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

putenv('CHURCHCRM_DISABLE_POSTHOG_TELEMETRY');
putenv('PHP_TEST_DISPOSABLE_DB');
(new \ReflectionProperty(TelemetryService::class, 'gitCheckoutOverride'))->setValue(null, false);
useFixturePluginRegistry();

// Boundaries, and the value on each side of every one.
foreach ([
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
] as $count => $expectedBucket) {
    Assert::same($expectedBucket, TelemetryService::sizeBucketFromCount($count), 'count ' . $count);
}

$sqlite = new PdoConnection('sqlite::memory:');
$sqlite->exec('CREATE TABLE person_per (per_ID INTEGER PRIMARY KEY)');
$sqlite->exec('CREATE TABLE family_fam (fam_ID INTEGER PRIMARY KEY)');
$sqlite->exec('CREATE TABLE config_cfg (cfg_name TEXT, cfg_value TEXT)');
$insertPerson = $sqlite->prepare('INSERT INTO person_per (per_ID) VALUES (?)');
$insertFamily = $sqlite->prepare('INSERT INTO family_fam (fam_ID) VALUES (?)');
for ($id = 1; $id <= 51; $id++) {
    $insertPerson->execute([$id]);
}
$insertFamily->execute([1]);

$container = Propel::getServiceContainer();
$container->setDefaultDatasource('default');
$container->setAdapterClass('default', 'sqlite');
$container->setConnection('default', new ConnectionWrapper($sqlite));
require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';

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
]);

$properties = TelemetryService::heartbeatProperties($currentVersion);
Assert::same('51-200', $properties['people_bucket']);
Assert::same('1-50', $properties['families_bucket']);

// Buckets only: neither the count nor a count-named field reaches the payload.
$serialized = json_encode($properties, JSON_THROW_ON_ERROR);
foreach (['people_count', 'families_count', 'people_total', 'families_total'] as $forbidden) {
    Assert::notContains($forbidden, $serialized);
}
Assert::contains('"people_bucket":"51-200"', $serialized);

// Size goes out on the heartbeat only: every other event skips the counts.
$countingConnection = new class($sqlite) extends PdoConnection {
    public int $sizeCountQueries = 0;
    public function __construct(private readonly PdoConnection $inner) {}
    public function getAttribute(int $attribute): mixed { return $this->inner->getAttribute($attribute); }
    public function prepare(string $statement, array $driverOptions = [])
    {
        if (str_contains($statement, 'COUNT(') && (str_contains($statement, 'person_per') || str_contains($statement, 'family_fam'))) {
            $this->sizeCountQueries++;
        }

        return $this->inner->prepare($statement, $driverOptions);
    }
};
$container->setConnection('default', new ConnectionWrapper($countingConnection));
$shared = (new \ReflectionMethod(TelemetryService::class, 'lifecycleProperties'))->invoke(null, $currentVersion);
Assert::false(array_key_exists('people_bucket', $shared));
Assert::same(0, $countingConnection->sizeCountQueries);
TelemetryService::heartbeatProperties($currentVersion);
Assert::same(2, $countingConnection->sizeCountQueries);

// A count that fails is left out, never sent as 0.
$sqlite->exec('DROP TABLE family_fam');
$partial = TelemetryService::heartbeatProperties($currentVersion);
Assert::same('51-200', $partial['people_bucket']);
Assert::false(array_key_exists('families_bucket', $partial));
