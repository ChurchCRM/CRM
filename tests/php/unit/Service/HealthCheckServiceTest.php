<?php

declare(strict_types=1);

use ChurchCRM\Service\HealthCheckService;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

/** A statement that returns canned rows. */
final class HealthFakeStatement extends PDOStatement
{
    public function __construct(private readonly array $rows)
    {
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        return $this->rows[0] ?? false;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        return $this->rows;
    }
}

/** A connection that answers the three queries the check runs, and records every query. */
final class HealthFakePdo extends PDO
{
    /** @var list<string> */
    public array $queries = [];

    /**
     * @param list<string> $tables
     * @param string|null $version The newest version_ver row; null for none.
     * @param bool $versionTableBroken Make the version query throw.
     */
    public function __construct(private readonly array $tables, private readonly ?string $version, private readonly bool $versionTableBroken = false)
    {
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->queries[] = $query;

        return match (true) {
            $query === 'SELECT 1' => new HealthFakeStatement([[1]]),
            $query === 'SHOW TABLES' => new HealthFakeStatement($this->tables),
            str_contains($query, 'version_ver') => $this->versionTableBroken
                ? throw new PDOException('Table version_ver is corrupt')
                : new HealthFakeStatement($this->version === null ? [] : [['ver_version' => $this->version]]),
            default => throw new LogicException("Unexpected query: $query"),
        };
    }
}

$configFile = static function (string $body): string {
    $path = tempnam(sys_get_temp_dir(), 'crm-health-config-');
    file_put_contents($path, $body);

    return $path;
};

$validConfig = $configFile(<<<'PHP'
<?php
$sSERVERNAME = 'database';
$dbPort = '3306';
$sUSER = 'churchcrm';
$sPASSWORD = 'secret';
$sDATABASE = 'churchcrm';
$sRootPath = '';
$URL[0] = 'http://localhost/';
PHP);

$check = static fn (string $config, HealthFakePdo|Throwable $db, string $software = '7.9.2', bool $firstAccountSet = true): string => HealthCheckService::check(
    $config,
    static function () use ($db): PDO {
        if ($db instanceof Throwable) {
            throw $db;
        }

        return $db;
    },
    $software,
    static fn (): bool => $firstAccountSet,
);
$tables = [['family_fam'], ['version_ver']];

// Ready: config readable, database answers, schema equals the software version.
Assert::same('ok', $check($validConfig, new HealthFakePdo($tables, '7.9.2')), 'matching versions are ok');

// The connection receives the settings from Config.php.
$received = [];
HealthCheckService::check($validConfig, static function (...$args) use (&$received): PDO {
    $received = $args;

    return new HealthFakePdo([['version_ver']], '7.9.2');
}, '7.9.2');
Assert::same(['database', '3306', 'churchcrm', 'churchcrm', 'secret'], $received, 'host, port, database, user and password come from Config.php');

// Config.php missing or unusable.
Assert::same('config', $check(sys_get_temp_dir() . '/crm-health-missing-' . bin2hex(random_bytes(4)) . '.php', new HealthFakePdo($tables, '7.9.2')), 'a missing config is reported as config');
Assert::same('config', $check($configFile("<?php\n\$sUSER = 'only-this';\n"), new HealthFakePdo($tables, '7.9.2')), 'a config without the database settings is reported as config');

// Database not reachable.
Assert::same('database', $check($validConfig, new PDOException('Connection refused')), 'an unreachable database is reported as database');

// Empty database: the first page request installs the schema, so this is not a fault.
Assert::same('install', $check($validConfig, new HealthFakePdo([], null)), 'a database with no tables is reported as install');

// Empty database that the bootstrap will not install: no wizard, no CHURCHCRM_ADMIN_PASSWORD, no setup Owner.
Assert::same('admin_password', $check($validConfig, new HealthFakePdo([], null), firstAccountSet: false), 'an empty database without a first account is reported as admin_password');
$wizardConfig = $configFile(file_get_contents($validConfig) . "\n\$installedByWizard = true;\n");
Assert::same('install', $check($wizardConfig, new HealthFakePdo([], null), firstAccountSet: false), 'the wizard creates its own Owner, so its config installs without the password');
Assert::same('ok', $check($validConfig, new HealthFakePdo($tables, '7.9.2'), firstAccountSet: false), 'the first-account rule only applies to an empty database');

// Schema older than the software: page requests upgrade it, so this is not a fault.
Assert::same('upgrade', $check($validConfig, new HealthFakePdo($tables, '7.9.1')), 'a database older than the software is reported as upgrade');
Assert::same('upgrade', $check($validConfig, new HealthFakePdo($tables, '7.9.2'), '7.10.0-dev'), 'a dev build newer than the database is reported as upgrade');

// Schema not current in a way no request fixes.
Assert::same('schema', $check($validConfig, new HealthFakePdo($tables, '8.0.0')), 'a database newer than the software is reported as schema');
Assert::same('schema', $check($validConfig, new HealthFakePdo($tables, null)), 'tables without a version row are reported as schema');
Assert::same('schema', $check($validConfig, new HealthFakePdo($tables, '7.9.2', versionTableBroken: true)), 'an unreadable version table is reported as schema');
Assert::same('ok', $check($validConfig, new HealthFakePdo($tables, '7.9.2-dev'), '7.9.2-dev'), 'a dev build matches its own version');

// Only ready, install and upgrade count as healthy.
foreach (['ok' => 200, 'install' => 200, 'upgrade' => 200, 'admin_password' => 503, 'config' => 503, 'database' => 503, 'schema' => 503] as $status => $code) {
    Assert::same($code, HealthCheckService::httpStatus($status), "$status answers $code");
}

// The check only reads.
$db = new HealthFakePdo($tables, '7.9.2');
$check($validConfig, $db);
foreach ($db->queries as $query) {
    Assert::match('~^(SELECT|SHOW) ~', $query, 'only read queries run');
}

// Config.php ends by loading LoadConfigs.php, which bootstraps the app and upgrades the database.
// With the health flag set, loading the config must not do that.
define('CHURCHCRM_HEALTH_CHECK', true);
$realShape = $configFile(
    "<?php\n\$sSERVERNAME = 'database';\n\$dbPort = '3306';\n\$sUSER = 'u';\n\$sPASSWORD = 'p';\n\$sDATABASE = 'd';\n\$sRootPath = '';\n\$URL[0] = 'http://localhost/';\n"
    . "require_once " . var_export(APP_ROOT . '/Include/LoadConfigs.php', true) . ";\n"
);
Assert::same('ok', $check($realShape, new HealthFakePdo($tables, '7.9.2')), 'a config that loads LoadConfigs.php is still read');
Assert::false(class_exists(ChurchCRM\Bootstrapper::class, false), 'reading the config does not bootstrap the app');

// By default the check uses the bootstrap's own rule for CHURCHCRM_ADMIN_PASSWORD.
$defaultRule = static fn (): string => HealthCheckService::check($validConfig, static fn (): PDO => new HealthFakePdo([], null), '7.9.2');
putenv('CHURCHCRM_ADMIN_PASSWORD');
Assert::same('admin_password', $defaultRule(), 'unset password: admin_password');
putenv('CHURCHCRM_ADMIN_PASSWORD=changeme');
Assert::same('admin_password', $defaultRule(), 'the seeded default does not count');
putenv('CHURCHCRM_ADMIN_PASSWORD=Operator-Chosen-Admin-42');
Assert::same('install', $defaultRule(), 'a chosen password: install');
putenv('CHURCHCRM_ADMIN_PASSWORD');
