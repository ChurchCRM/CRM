<?php

declare(strict_types=1);

use ChurchCRM\Backup\BackupJob;
use ChurchCRM\Backup\RestoreJob;
use ChurchCRM\Backup\RestoreMissingTablesException;
use ChurchCRM\Backup\RestoreRequiredTables;
use ChurchCRM\Backup\RestoreRolledBackException;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\SQLUtils;
use ChurchCRM\Utils\VersionUtils;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

SystemURLs::init('', [], APP_ROOT);
(new ReflectionProperty(LoggerUtils::class, 'appLogger'))->setValue(null, new Logger('test', [new NullHandler()]));
$tablesOf = static function (string $sql): array {
    preg_match_all('~^\s*CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?~mi', $sql, $matches);

    return $matches[1];
};
$installed = $tablesOf(file_get_contents(APP_ROOT . '/mysql/install/Install.sql'));
$current = VersionUtils::getInstalledVersion();

Assert::same([], RestoreRequiredTables::missing($current, $installed, $installed));
Assert::same([], RestoreRequiredTables::missing($current, array_map(strtoupper(...), $installed), $installed), 'Names compare without case');
$partial = array_values(array_diff($installed, ['family_fam', 'pledge_plg']));
Assert::same(['family_fam', 'pledge_plg'], RestoreRequiredTables::missing($current, $partial, $installed));
Assert::same(['family_fam'], RestoreRequiredTables::missing($current, $partial, array_diff($installed, ['pledge_plg'])), 'A table the replaced database lacked is not required');

Assert::same([], RestoreRequiredTables::missing('7.9.2', array_diff($installed, ['userconfig_default']), $installed), 'The 7.9.3 upgrade creates userconfig_default');

// Every older release's backup restores: the upgrade creates the tables it predates.
$fixtures = glob(dirname(__DIR__, 4) . '/cypress/fixtures/upgrade/*.sql');
Assert::true(count($fixtures) >= 4, 'The upgrade fixtures are found');
foreach ($fixtures as $fixture) {
    $sql = file_get_contents($fixture);
    preg_match('~INSERT INTO `version_ver`.*?;~s', $sql, $versionRows);
    preg_match_all("~'(\\d+\\.\\d+\\.\\d+)'~", $versionRows[0], $versions);
    $tables = $tablesOf($sql);
    $version = end($versions[1]);
    Assert::same([], RestoreRequiredTables::missing($version, $tables, $installed), basename($fixture));
    if (in_array('church_location', $tables, true)) {
        Assert::same(['locations'], RestoreRequiredTables::missing($version, array_diff($tables, ['church_location']), $installed), basename($fixture) . ': a rename needs its source');
    }
}

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'restore_required_' . bin2hex(random_bytes(6));
$dir = sys_get_temp_dir() . '/crm-required-' . bin2hex(random_bytes(6));
mkdir($dir, 0700);
$restoreSqlBackup = static function (string $file): void {
    $job = (new ReflectionClass(RestoreJob::class))->newInstanceWithoutConstructor();
    (new ReflectionMethod(RestoreJob::class, 'restoreSQLBackup'))->invoke($job, $file);
};
$tablesAndRows = static fn ($db): array => array_map(
    static fn (string $table): string => $table . ' ' . $db->query("SELECT COUNT(*) FROM `$table`")->fetchColumn(),
    $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN),
);

try {
    $admin->exec("CREATE DATABASE `$schema`");
    $schemaDsn = $dsn . ';dbname=' . $schema;
    $container = Propel::getServiceContainer();
    $container->closeConnections();
    $container->setAdapterClass('default', 'mysql');
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $schemaDsn, 'user' => $user, 'password' => $password]);
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    $db = Propel::getConnection();
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $db);
    $db->prepare('INSERT INTO version_ver (ver_version, ver_update_start, ver_update_end) VALUES (?, NOW(), NOW())')->execute([$current]);
    $db->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered) VALUES (10, 'Rivera', NOW())");
    $db->exec("INSERT INTO pledge_plg (plg_FamID, plg_amount, plg_NonDeductible, plg_GroupKey, plg_PledgeOrPayment, plg_date, plg_DateLastEdited, plg_EditedBy) VALUES (10, 50, 0, 'cash|0|10|1|2026-12-26', 'Payment', CURDATE(), NOW(), 1)");
    BackupJob::dumpDatabase($schemaDsn, $user, $password, "$dir/full.sql");
    $live = $tablesAndRows($db);

    // A phpMyAdmin export of only some tables is refused, and the live data stays.
    $cut = preg_replace('~^(/\*!\d+ )?(DROP TABLE IF EXISTS|CREATE TABLE|INSERT INTO|LOCK TABLES|ALTER TABLE) `(family_fam|pledge_plg)`.*?;$~ms', '', file_get_contents("$dir/full.sql"), -1, $removed);
    Assert::true($removed >= 4);
    file_put_contents("$dir/partial.sql", $cut);
    $refused = Assert::exception(fn () => $restoreSqlBackup("$dir/partial.sql"), RestoreRolledBackException::class);
    Assert::type(RestoreMissingTablesException::class, $refused->getPrevious());
    Assert::same(['family_fam', 'pledge_plg'], $refused->getPrevious()->tables);
    Assert::same($live, $tablesAndRows($db));
    Assert::same(1, (int) $db->query('SELECT COUNT(*) FROM user_usr INNER JOIN person_per ON per_ID = usr_per_ID')->fetchColumn());


    $restoreSqlBackup("$dir/full.sql");
    Assert::same($live, $tablesAndRows($db), 'A full backup restores');

    // A table this database never had is not required of its own backup.
    $db->exec('DROP TABLE whycame_why');
    BackupJob::dumpDatabase($schemaDsn, $user, $password, "$dir/own-gap.sql");
    $withoutWhyCame = $tablesAndRows($db);
    $restoreSqlBackup("$dir/own-gap.sql");
    Assert::same($withoutWhyCame, $tablesAndRows($db));
} finally {
    Propel::getServiceContainer()->closeConnections();
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
    array_map(unlink(...), glob("$dir/*"));
    rmdir($dir);
}
