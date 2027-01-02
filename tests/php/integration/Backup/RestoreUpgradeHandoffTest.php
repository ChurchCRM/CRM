<?php

declare(strict_types=1);

use ChurchCRM\Backup\BackupJob;
use ChurchCRM\Backup\BackupType;
use ChurchCRM\Backup\LiveSchemaSetAside;
use ChurchCRM\Backup\RestoreJob;
use ChurchCRM\Backup\RestoreRolledBackException;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\UpgradeProgressRepository;
use ChurchCRM\Service\UpgradeService;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\SQLImportException;
use ChurchCRM\Utils\SQLUtils;
use ChurchCRM\Utils\SystemIdentity;
use ChurchCRM\Utils\VersionUtils;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

// A restored backup from an older version keeps the previous database aside until its upgrade
// finishes over the following page loads, and gives way to it when an upgrade file fails (#14148).
(new ReflectionProperty(LoggerUtils::class, 'appLogger'))->setValue(null, new Logger('test', [new NullHandler()]));
$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'restore_handoff_' . bin2hex(random_bytes(6));
$older = $schema . '_older';
$root = sys_get_temp_dir() . '/crm-handoff-' . bin2hex(random_bytes(6));
mkdir($root . '/mysql', 0700, true);
mkdir($root . '/scripts');
mkdir($root . '/Images/Person', 0700, true);
mkdir($root . '/persistent/Family', 0700, true);
symlink($root . '/persistent/Family', $root . '/Images/Family');
mkdir($root . '/dumps');
symlink(APP_ROOT . '/mysql/install', $root . '/mysql/install');
symlink(APP_ROOT . '/locale', $root . '/locale');
symlink(APP_ROOT . '/vendor', $root . '/vendor');
file_put_contents($root . '/composer.json', '{"version":"90.0.1"}');
file_put_contents($root . '/mysql/upgrade.json', json_encode([
    ['versions' => ['90.0.0'], 'scripts' => ['/scripts/first.sql', '/scripts/second.sql'], 'dbVersion' => '90.0.1'],
], JSON_THROW_ON_ERROR));
file_put_contents($root . '/scripts/first.sql', 'CREATE TABLE upgrade_marker (id INT PRIMARY KEY);');
$secondSucceeds = static fn (): int|false => file_put_contents($root . '/scripts/second.sql', 'INSERT INTO upgrade_marker VALUES (1);');
$secondFails = static fn (): int|false => file_put_contents($root . '/scripts/second.sql', 'SELECT missing_upgrade_column FROM upgrade_marker;');
SystemURLs::init('', [], $root);
SystemConfig::init();

$undone = false;
$recover = static function (bool &$restoreUndone = false): bool {
    VersionUtils::resetCache();

    return LiveSchemaSetAside::recoverAbandoned($restoreUndone);
};
$restore = static function (string $file): RestoreJob {
    VersionUtils::resetCache();
    $job = (new ReflectionClass(RestoreJob::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty(RestoreJob::class, 'BackupType'))->setValue($job, (string) BackupType::SQL);
    (new ReflectionMethod(RestoreJob::class, 'restoreSQLBackup'))->invoke($job, $file);
    (new ReflectionMethod(RestoreJob::class, 'keepRestoredData'))->invoke($job);

    return $job;
};
$restoreArchive = static function (string $file, bool $handOff = true): void {
    VersionUtils::resetCache();
    $job = (new ReflectionClass(RestoreJob::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty(RestoreJob::class, 'BackupType'))->setValue($job, (string) BackupType::FULL_BACKUP);
    (fn (): SplFileInfo => $this->RestoreFile = new SplFileInfo($file))->call($job);
    (new ReflectionMethod(RestoreJob::class, 'restoreFullBackup'))->invoke($job);
    if ($handOff) {
        (new ReflectionMethod(RestoreJob::class, 'keepRestoredData'))->invoke($job);
    }
};
$images = static function () use ($root): array {
    $found = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/Images", FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS));
    foreach ($files as $entry) {
        $found[substr($entry->getPathname(), strlen("$root/Images/"))] = file_get_contents($entry->getPathname());
    }
    ksort($found);

    return $found;
};
$png = static function (int $red): string {
    $image = imagecreatetruecolor(1, 1);
    imagefill($image, 0, 0, imagecolorallocate($image, $red, 0, 0));
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
};
$families = static fn ($db): array => $db->query('SELECT fam_Name FROM family_fam ORDER BY fam_ID')->fetchAll(PDO::FETCH_COLUMN);
$setAsideNames = static fn ($db): array => array_values(array_filter(
    $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN),
    static fn (string $name): bool => str_starts_with($name, LiveSchemaSetAside::PREFIX),
));
$signIn = static fn ($db): array => $db->query('SELECT usr_per_ID, usr_Password FROM user_usr INNER JOIN person_per ON per_ID = usr_per_ID ORDER BY usr_per_ID')->fetchAll(PDO::FETCH_NUM);
$database = static function (string $name, string $version, string $family) use ($admin, $dsn, $user, $password): void {
    $admin->exec("CREATE DATABASE `$name`");
    $db = new PDO($dsn . ';dbname=' . $name, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $db);
    $db->prepare('INSERT INTO version_ver (ver_version, ver_update_start, ver_update_end) VALUES (?, NOW(), NOW())')->execute([$version]);
    $db->prepare('INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered) VALUES (10, ?, NOW())')->execute([$family]);
};

try {
    $database($schema, '90.0.1', 'Previous');
    $container = Propel::getServiceContainer();
    $container->closeConnections();
    $container->setAdapterClass('default', 'mysql');
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $schema, 'user' => $user, 'password' => $password]);
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    Propel::disableInstancePooling();
    require_once APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';
    $database($older, '90.0.0', 'Restored');
    $admin->exec("UPDATE `$schema`.user_usr SET usr_Password = 'previous-hash'");
    BackupJob::dumpDatabase($dsn . ';dbname=' . $older, $user, $password, "$root/dumps/older.sql");
    $db = Propel::getConnection();
    BackupJob::dumpDatabase($dsn . ';dbname=' . $schema, $user, $password, "$root/dumps/previous.sql");
    $previousSignIn = $signIn($db);
    $startOver = static function () use ($restore, $root, $db, $families, $setAsideNames): void {
        $restore("$root/dumps/previous.sql");
        Assert::same(['Previous'], $families($db));
        Assert::same([], $setAsideNames($db), 'A backup of the running version is kept at once');
    };

    // The upgrade runs one file per page load; the previous database stays aside until it is done.
    $secondSucceeds();
    $restore("$root/dumps/older.sql");
    Assert::same(['Restored'], $families($db));
    Assert::notSame([], $setAsideNames($db));
    Assert::true($recover());
    Assert::notSame([], $setAsideNames($db), 'A page load before the upgrade keeps waiting');
    Assert::false(UpgradeService::upgradeDatabaseVersion(true));
    Assert::true($recover());
    Assert::notSame([], $setAsideNames($db), 'A page load part way through the upgrade keeps waiting');
    Assert::true(UpgradeService::upgradeDatabaseVersion(true));
    Assert::true($recover($undone));
    Assert::false($undone);
    Assert::same([], $setAsideNames($db), 'The finished upgrade keeps the restored database');
    Assert::same(['Restored'], $families($db));
    Assert::same('90.0.1', VersionUtils::getDBVersion());
    Assert::false(LiveSchemaSetAside::putBackFailedUpgrade(), 'Nothing waits after the restore is kept');

    // A failed upgrade file puts the previous database back, and staff sign in to it as before.
    $startOver();
    $secondFails();
    $restore("$root/dumps/older.sql");
    Assert::false(UpgradeService::upgradeDatabaseVersion(true));
    Assert::exception(static fn (): bool => UpgradeService::upgradeDatabaseVersion(true), SQLImportException::class);
    Assert::true(LiveSchemaSetAside::putBackFailedUpgrade());
    Assert::same(['Previous'], $families($db));
    Assert::same($previousSignIn, $signIn($db));
    Assert::same('90.0.1', VersionUtils::getDBVersion());
    Assert::same([], $setAsideNames($db));
    Assert::false((bool) $db->query("SHOW TABLES LIKE 'upgrade_marker'")->fetchColumn());

    // A request that ended inside an upgrade file leaves a started row: the next page load puts the previous database back.
    $startOver();
    $restore("$root/dumps/older.sql");
    Assert::false(UpgradeService::upgradeDatabaseVersion(true));
    (new UpgradeProgressRepository($db))->start('90.0.1', '/scripts/second.sql', date('Y-m-d H:i:s'));
    Assert::true($recover($undone));
    Assert::true($undone, 'The page load that puts the previous database back reports the restore undone');
    Assert::same(['Previous'], $families($db));
    Assert::same([], $setAsideNames($db));

    // Unfinished rows a backup carries from its own past are not this upgrade's.
    $secondSucceeds();
    $admin->exec("CREATE TABLE `$older`.database_upgrade_progress (target_version VARCHAR(50) NOT NULL, script_path VARCHAR(255) NOT NULL, status VARCHAR(10) NOT NULL, started_at DATETIME NOT NULL, PRIMARY KEY (target_version, script_path))");
    $admin->exec("INSERT INTO `$older`.database_upgrade_progress VALUES ('80.0.0', '/scripts/old.sql', 'reported', NOW())");
    BackupJob::dumpDatabase($dsn . ';dbname=' . $older, $user, $password, "$root/dumps/older-journal.sql");
    $restore("$root/dumps/older-journal.sql");
    Assert::true($recover());
    Assert::notSame([], $setAsideNames($db));
    Assert::false(UpgradeService::upgradeDatabaseVersion(true));
    Assert::true(UpgradeService::upgradeDatabaseVersion(true));
    Assert::true($recover());
    Assert::same(['Restored'], $families($db));
    Assert::same([], $setAsideNames($db));

    // Photos the restored data does not use stay until the restore is kept: a put-back still needs them.
    $startOver();
    $photo = "$root/Images/Person/0f9b6c3e-2a41-4d7e-9c55-6f1d2e3a4b5c.jpg";
    file_put_contents($photo, 'jpg');
    $restore("$root/dumps/older.sql");
    Assert::true(is_file($photo));
    Assert::false(UpgradeService::upgradeDatabaseVersion(true));
    Assert::true(UpgradeService::upgradeDatabaseVersion(true));
    Assert::true($recover());
    Assert::false(is_file($photo), 'The kept restore removes the photos its people do not use');

    // A full archive from an older version holds the live images, logos and the linked photo folder's
    // files included, until its upgrade is done: a failed upgrade puts them back with the previous data.
    $startOver();
    $kept = '3c2b1a90-1d4e-4f6a-8b7c-9d0e1f2a3b4c';
    $added = '5e4d3c2b-1a09-4f8e-9d7c-6b5a4f3e2d1c';
    $archiveOnly = '7a6b5c4d-3e2f-4a1b-8c9d-0e1f2a3b4c5d';
    $db->exec("UPDATE family_fam SET fam_Guid = '$kept' WHERE fam_ID = 10");
    $db->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered, fam_Guid) VALUES (11, 'Added', NOW(), '$added')");
    $admin->exec("UPDATE `$older`.family_fam SET fam_Guid = '$kept' WHERE fam_ID = 10");
    $admin->exec("INSERT INTO `$older`.family_fam (fam_ID, fam_Name, fam_DateEntered, fam_Guid) VALUES (12, 'Archive only', NOW(), '$archiveOnly')");
    BackupJob::dumpDatabase($dsn . ';dbname=' . $older, $user, $password, "$root/dumps/older-photos.sql");
    $live = ["Family/$kept.png" => $png(10), "Family/$added.png" => $png(20), 'church-logo.png' => $png(30)];
    $archived = ["Family/$kept.png" => $png(40), "Family/$archiveOnly.png" => $png(50), 'Person/42.png' => $png(70), 'church-logo.png' => $png(60)];
    foreach ($live as $name => $bytes) {
        file_put_contents("$root/Images/$name", $bytes);
    }
    $archive = new PharData("$root/dumps/older-full.tar");
    $archive->addFile("$root/dumps/older-photos.sql", 'ChurchCRM-Database.sql');
    foreach ($archived as $name => $bytes) {
        $archive->addFromString("Images/$name", $bytes);
    }
    $secondFails();
    $restoreArchive("$root/dumps/older-full.tar");
    Assert::same(['Restored', 'Archive only'], $families($db));
    foreach ($archived as $name => $bytes) {
        Assert::same($bytes, $images()[$name], "$name comes from the archive while the upgrade runs");
    }
    Assert::false(UpgradeService::upgradeDatabaseVersion(true));
    Assert::exception(static fn (): bool => UpgradeService::upgradeDatabaseVersion(true), SQLImportException::class);
    Assert::true(LiveSchemaSetAside::putBackFailedUpgrade());
    Assert::same(['Previous', 'Added'], $families($db));
    Assert::same($live, $images(), 'The previous images are back, and the archive-only photos are gone');
    Assert::true(is_link("$root/Images/Family"));

    // A put-back that stops after the tables are back finishes on the next page load, with the held images and the previous system ID.
    $db->exec("REPLACE INTO config_cfg (cfg_name, cfg_value) VALUES ('sSystemID', 'previous-system-id')");
    $restoreArchive("$root/dumps/older-full.tar");
    SystemIdentity::adopt('restored-system-id');
    Assert::false(UpgradeService::upgradeDatabaseVersion(true));
    Assert::exception(static fn (): bool => UpgradeService::upgradeDatabaseVersion(true), SQLImportException::class);
    chmod("$root/Images/Person", 0555);
    try {
        Assert::exception(static fn (): bool => LiveSchemaSetAside::putBackFailedUpgrade(), RuntimeException::class);
    } finally {
        chmod("$root/Images/Person", 0755);
    }
    Assert::same(['Previous', 'Added'], $families($db));
    Assert::true($recover($undone));
    Assert::true($undone, 'The page load that finishes the put-back reports the restore undone');
    Assert::same($live, $images(), 'The resumed put-back returns the held images');
    Assert::same('previous-system-id', SystemIdentity::read());
    Assert::same([], $setAsideNames($db));

    // A live image that cannot be held stops the restore; the images not yet held stay where they are.
    file_put_contents("$root/Images/Person/7.png", $png(90));
    chmod("$root/Images/Person", 0555);
    set_error_handler(static fn (): bool => true, E_WARNING);
    try {
        Assert::exception(static fn () => $restoreArchive("$root/dumps/older-full.tar"), RestoreRolledBackException::class);
    } finally {
        restore_error_handler();
        chmod("$root/Images/Person", 0755);
    }
    Assert::same(['Previous', 'Added'], $families($db));
    $withHeldBack = $live + ['Person/7.png' => $png(90)];
    ksort($withHeldBack);
    Assert::same($withHeldBack, $images());
    Assert::same([], $setAsideNames($db));
    unlink("$root/Images/Person/7.png");

    // An archive whose images cannot be copied puts the previous data back at once.
    mkdir("$root/Images/Family/blocked.png");
    $blocked = new PharData("$root/dumps/older-blocked.tar");
    $blocked->addFile("$root/dumps/older-photos.sql", 'ChurchCRM-Database.sql');
    $blocked->addFromString('Images/Family/blocked.png', $png(80));
    set_error_handler(static fn (): bool => true, E_WARNING);
    try {
        Assert::exception(static fn () => $restoreArchive("$root/dumps/older-blocked.tar"), RestoreRolledBackException::class);
    } finally {
        restore_error_handler();
        rmdir("$root/Images/Family/blocked.png");
    }
    Assert::same(['Previous', 'Added'], $families($db));
    Assert::same($live, $images());
    Assert::same([], $setAsideNames($db));

    // A restore that ends before its images are in place leaves no upgrade waiting: the next page load puts everything back.
    $restoreArchive("$root/dumps/older-full.tar", false);
    Assert::true($recover($undone));
    Assert::false($undone, 'A restore put back before its upgrade started was never in use');
    Assert::same(['Previous', 'Added'], $families($db));
    Assert::same($live, $images());
    Assert::same([], $setAsideNames($db));

    $secondSucceeds();
    $restoreArchive("$root/dumps/older-full.tar");
    Assert::false(UpgradeService::upgradeDatabaseVersion(true));
    Assert::true(UpgradeService::upgradeDatabaseVersion(true));
    Assert::true($recover());
    Assert::same(['Restored', 'Archive only'], $families($db));
    Assert::same($archived, $images(), 'The kept restore drops the held images');
    Assert::true(is_link("$root/Images/Family"));

    // A full archive from the running version keeps the previous data and images aside until its images are in place:
    // an image copy that fails partway puts both back, and a complete copy keeps the archive (#14149).
    $startOver();
    foreach (array_keys($images()) as $name) {
        unlink("$root/Images/$name");
    }
    $heldFolders = static fn (): array => array_merge(
        glob("$root/Images/" . LiveSchemaSetAside::HELD_FOLDER) ?: [],
        glob("$root/Images/*/" . LiveSchemaSetAside::HELD_FOLDER) ?: [],
    );
    $db->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered) VALUES (13, 'Current archive', NOW())");
    BackupJob::dumpDatabase($dsn . ';dbname=' . $schema, $user, $password, "$root/dumps/current.sql");
    $db->exec('DELETE FROM family_fam WHERE fam_ID = 13');
    $currentLive = ['Family/1.png' => $png(11), 'Person/1.png' => $png(12), 'Person/2.png' => $png(13), 'church-logo.png' => $png(14)];
    $currentArchived = ['Family/1.png' => $png(21), 'Family/3.png' => $png(22), 'Person/1.png' => $png(23), 'Person/4.png' => $png(24), 'church-logo.png' => $png(25)];
    foreach ($currentLive as $name => $bytes) {
        file_put_contents("$root/Images/$name", $bytes);
    }
    $current = new PharData("$root/dumps/current-full.tar");
    $current->addFile("$root/dumps/current.sql", 'ChurchCRM-Database.sql');
    $currentBlocked = new PharData("$root/dumps/current-blocked.tar");
    $currentBlocked->addFile("$root/dumps/current.sql", 'ChurchCRM-Database.sql');
    foreach ($currentArchived as $name => $bytes) {
        $current->addFromString("Images/$name", $bytes);
        $currentBlocked->addFromString("Images/$name", $bytes);
    }
    $currentBlocked->addFromString('Images/Person/blocked.png', $png(26));
    mkdir("$root/Images/Person/blocked.png");
    set_error_handler(static fn (): bool => true, E_WARNING);
    try {
        Assert::exception(static fn () => $restoreArchive("$root/dumps/current-blocked.tar"), RestoreRolledBackException::class);
    } finally {
        restore_error_handler();
        rmdir("$root/Images/Person/blocked.png");
    }
    Assert::same(['Previous'], $families($db));
    Assert::same($currentLive, $images(), 'A failed image copy returns the previous images and removes the copied ones');
    Assert::same([], $setAsideNames($db));
    Assert::same([], $heldFolders());

    // A folder in the archive where a live photo is would keep that photo from going back: the restore stops before any image moves.
    $folderOverPhoto = new PharData("$root/dumps/current-folder-over-photo.tar");
    $folderOverPhoto->addFile("$root/dumps/current.sql", 'ChurchCRM-Database.sql');
    $folderOverPhoto->addFromString('Images/Family/3.png', $png(27));
    $folderOverPhoto->addFromString('Images/Person/1.png/child.png', $png(28));
    Assert::exception(static fn () => $restoreArchive("$root/dumps/current-folder-over-photo.tar"), RestoreRolledBackException::class);
    Assert::same(['Previous'], $families($db));
    Assert::same($currentLive, $images());
    Assert::same([], $setAsideNames($db));
    Assert::same([], $heldFolders());

    $restoreArchive("$root/dumps/current-full.tar", false);
    Assert::notSame([], $setAsideNames($db), 'The previous database waits until the images are in place');
    Assert::true($recover($undone));
    Assert::false($undone);
    Assert::same(['Previous'], $families($db));
    Assert::same($currentLive, $images(), 'A restore that stops before its images are kept is put back, images included');
    Assert::same([], $setAsideNames($db));
    Assert::same([], $heldFolders());

    $restoreArchive("$root/dumps/current-full.tar");
    Assert::same(['Previous', 'Current archive'], $families($db));
    Assert::same($currentArchived, $images());
    Assert::same([], $setAsideNames($db), 'A complete archive of the running version is kept at once');
    Assert::same([], $heldFolders());

    // Real ChurchInfo and ChurchCRM backups still upgrade, one file per page load, and are kept at the end.
    SystemURLs::init('', [], APP_ROOT);
    VersionUtils::resetCache();
    $running = VersionUtils::getInstalledVersion();
    $db->exec('DELETE FROM version_ver');
    $db->prepare('INSERT INTO version_ver (ver_version, ver_update_start, ver_update_end) VALUES (?, NOW(), NOW())')->execute([$running]);
    $db->exec('UPDATE user_usr SET usr_IsOwner = 1 WHERE usr_per_ID = 1');
    $db->exec("INSERT INTO role_rol (rol_Key, rol_Name, rol_Kind) VALUES ('greeters', 'Greeters', 'custom')");
    $db->exec("INSERT INTO role_grant_rgr (rgr_rol_ID, rgr_Permission, rgr_Scope) SELECT rol_ID, 'people.update', 'all' FROM role_rol WHERE rol_Key = 'greeters'");
    $db->exec("INSERT INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedAt) SELECT 1, rol_ID, NOW() FROM role_rol WHERE rol_Key = 'greeters'");
    $access = static fn ($db): array => [
        $db->query('SELECT rol_ID, rol_Key, rol_Kind, rol_Disabled FROM role_rol ORDER BY rol_ID')->fetchAll(PDO::FETCH_NUM),
        $db->query('SELECT rgr_rol_ID, rgr_Permission, rgr_Scope FROM role_grant_rgr ORDER BY rgr_rol_ID, rgr_Permission')->fetchAll(PDO::FETCH_NUM),
        $db->query('SELECT uro_usr_ID, uro_rol_ID FROM user_role_uro ORDER BY uro_usr_ID, uro_rol_ID')->fetchAll(PDO::FETCH_NUM),
        $db->query('SELECT usr_per_ID FROM user_usr WHERE usr_IsOwner = 1')->fetchAll(PDO::FETCH_NUM),
    ];
    $previousAccess = $access($db);
    BackupJob::dumpDatabase($dsn . ';dbname=' . $schema, $user, $password, "$root/dumps/previous-current.sql");
    foreach (['churchinfo-1.3.1.sql', 'churchcrm-6.0.0.sql'] as $fixture) {
        $restore("$root/dumps/previous-current.sql");
        Assert::same([], $setAsideNames($db));
        $restore(dirname(__DIR__, 4) . '/cypress/fixtures/upgrade/' . $fixture);
        $loads = 0;
        do {
            Assert::true($recover(), $fixture);
            Assert::notSame([], $setAsideNames($db), "$fixture: the previous database waits through load $loads");
            $_SESSION = [];
            $done = UpgradeService::upgradeDatabaseVersion(true);
        } while (!$done && ++$loads < 500);
        Assert::true($done, "$fixture upgrades");
        Assert::true($loads > 20, "$fixture upgrades over $loads page loads");
        Assert::true($recover());
        Assert::same([], $setAsideNames($db), "$fixture is kept once upgraded");
        Assert::same($running, VersionUtils::getDBVersion());
    }

    // An upgrade that stops after the role scripts started on the restored data puts back the previous roles and Owner.
    $restore("$root/dumps/previous-current.sql");
    $restore(dirname(__DIR__, 4) . '/cypress/fixtures/upgrade/churchcrm-6.0.0.sql');
    $loads = 0;
    while (version_compare(VersionUtils::getDBVersion(), '7.9.3', '<') && ++$loads < 500) {
        Assert::true($recover());
        $_SESSION = [];
        UpgradeService::upgradeDatabaseVersion(true);
    }
    Assert::true($recover());
    $_SESSION = [];
    UpgradeService::upgradeDatabaseVersion(true);
    Assert::notSame($previousAccess, $access($db), 'The restored data has its own roles');
    (new UpgradeProgressRepository($db))->start($running, '/mysql/upgrade/7.10.0-groupprop-master-key.sql', date('Y-m-d H:i:s'));
    Assert::true($recover());
    Assert::same([], $setAsideNames($db));
    Assert::same($previousAccess, $access($db));
    Assert::same($running, VersionUtils::getDBVersion());
} finally {
    Propel::getServiceContainer()->closeConnections();
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
    $admin->exec("DROP DATABASE IF EXISTS `$older`");
    // Links are removed, never followed: three of them point into the app.
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        $entry->isLink() || $entry->isFile() ? unlink($entry->getPathname()) : rmdir($entry->getPathname());
    }
    rmdir($root);
}
