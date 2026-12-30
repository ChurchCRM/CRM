<?php

declare(strict_types=1);

use ChurchCRM\Backup\BackupJob;
use ChurchCRM\Backup\LiveSchemaSetAside;
use ChurchCRM\Backup\RestoreDatabaseStatementException;
use ChurchCRM\Backup\RestoreNewerBackupException;
use ChurchCRM\Backup\RestoreJob;
use ChurchCRM\Backup\RestorePrivilegeException;
use ChurchCRM\Backup\RestoreReservedNameException;
use ChurchCRM\Backup\RestoreRolledBackException;
use ChurchCRM\Backup\RestoreTriggerCharsetException;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\SchemaRebuildLock;
use ChurchCRM\Utils\SQLImportException;
use ChurchCRM\Utils\SQLUtils;
use ChurchCRM\Utils\VersionUtils;
use Ifsnop\Mysqldump\Mysqldump;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';
SystemURLs::init('', [], APP_ROOT);

// A restore moves the live schema aside, imports, and keeps the import or puts the live schema back (#13859).
$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$isMariaDb = str_contains((string) $admin->query('SELECT VERSION()')->fetchColumn(), 'MariaDB');
$schema = 'restore_setaside_' . bin2hex(random_bytes(6));
$scratch = $schema . '_names';
$exports = $schema . '_exports';
$accented = $schema . '_église';
$restricted = 'crmrb_test_' . bin2hex(random_bytes(4));
$restrictedPassword = bin2hex(random_bytes(12));
$dir = sys_get_temp_dir() . '/crm-setaside-' . bin2hex(random_bytes(6));
mkdir($dir, 0700);
$child = null;
(new ReflectionProperty(LoggerUtils::class, 'appLogger'))->setValue(null, new Logger('test', [new NullHandler()]));

$quote = static fn (string $name): string => '`' . str_replace('`', '``', $name) . '`';

// Every table, view and trigger as the server prints it, with each table's row count and each trigger's place
// and the character set context a rollback keeps. The application's dump writes triggers from a utf8 client.
// MySQL prints a column's CHARACTER SET only when its DDL named it: the dump does, Install.sql does not.
$snapshot = static function ($db, bool $withContext = true) use ($quote): array {
    $objects = [];
    foreach ($db->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as [$name, $type]) {
        if ($type === 'VIEW') {
            $objects["view $name"] = $db->query('SHOW CREATE VIEW ' . $quote($name))->fetchColumn(1);
        } else {
            $objects["table $name"] = preg_replace('/ CHARACTER SET \w+ COLLATE /', ' COLLATE ', $db->query('SHOW CREATE TABLE ' . $quote($name))->fetchColumn(1))
                . "\nrows: " . $db->query('SELECT COUNT(*) FROM ' . $quote($name))->fetchColumn();
        }
    }
    foreach ($db->query('SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, ACTION_TIMING, EVENT_MANIPULATION, ACTION_ORDER, ACTION_STATEMENT, CHARACTER_SET_CLIENT, COLLATION_CONNECTION, DATABASE_COLLATION FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()')->fetchAll(PDO::FETCH_NUM) as [$trigger, $table, $timing, $event, $order, $body, $client, $collation, $databaseCollation]) {
        $objects["trigger $trigger"] = "$timing $event ON $table, number $order" . ($withContext ? ", $client $collation $databaseCollation" : '') . ": $body";
    }
    $objects['database defaults'] = implode(' ', $db->query('SELECT DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = DATABASE()')->fetch(PDO::FETCH_NUM));
    ksort($objects);

    return $objects;
};
$setAsideNames = static fn ($db): array => array_values(array_filter(
    $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN),
    static fn (string $name): bool => str_starts_with($name, LiveSchemaSetAside::PREFIX),
));
$restoreSqlBackup = static function (string $file): void {
    $job = (new ReflectionClass(RestoreJob::class))->newInstanceWithoutConstructor();
    (new ReflectionMethod(RestoreJob::class, 'restoreSQLBackup'))->invoke($job, $file);
};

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
    $db->prepare('INSERT INTO version_ver (ver_version, ver_update_start, ver_update_end) VALUES (?, NOW(), NOW())')->execute([VersionUtils::getInstalledVersion()]);
    $db->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered) VALUES (10, 'Rivera', NOW())");
    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_fam_ID, per_Suffix, per_DateEntered) VALUES (101, 'Ann', 'Rivera', 10, '', NOW()), (102, 'Ben', 'Rivera', 10, 'Jr.', NOW())");

    // InnoDB foreign key names are unique across a database, and so are CHECK names on MySQL:
    // a table moved aside under another name still holds them.
    $admin->exec("CREATE DATABASE `$scratch`");
    $admin->exec("CREATE TABLE `$scratch`.`parent` (`id` INT PRIMARY KEY) ENGINE=InnoDB");
    $admin->exec("CREATE TABLE `$scratch`.`child` (`p` INT, CONSTRAINT `fk_child` FOREIGN KEY (`p`) REFERENCES `parent` (`id`), CONSTRAINT `child_chk` CHECK (`p` > 0)) ENGINE=InnoDB");
    $admin->exec("RENAME TABLE `$scratch`.`child` TO `$scratch`.`crmrb_child`");
    Assert::exception(
        fn () => $admin->exec("CREATE TABLE `$scratch`.`child` (`p` INT, CONSTRAINT `fk_child` FOREIGN KEY (`p`) REFERENCES `parent` (`id`)) ENGINE=InnoDB"),
        PDOException::class,
    );
    $createCheck = fn () => $admin->exec("CREATE TABLE `$scratch`.`child` (`p` INT, CONSTRAINT `child_chk` CHECK (`p` > 0)) ENGINE=InnoDB");
    if ($isMariaDb) {
        $createCheck();
    } else {
        Assert::exception($createCheck, PDOException::class);
    }

    // A crmrb_ table outside a restore is the church's data: backed up, left alone, and no restore starts over it.
    $db->exec('CREATE TABLE `crmrb_leftover` (`id` INT) ENGINE=InnoDB');
    BackupJob::dumpDatabase($schemaDsn, $user, $password, "$dir/leftover.sql");
    Assert::contains('CREATE TABLE `crmrb_leftover`', file_get_contents("$dir/leftover.sql"));
    Assert::true(LiveSchemaSetAside::recoverAbandoned());
    Assert::exception(fn (): LiveSchemaSetAside => LiveSchemaSetAside::begin($db), RestoreReservedNameException::class);
    Assert::same(['crmrb_leftover'], $setAsideNames($db));
    $db->exec('DROP TABLE `crmrb_leftover`');

    // A live database with a view and a trigger, backed up by the application. The import skips
    // statements that name a DEFINER, so the copy restored here has them removed: the backup's
    // view and trigger then claim the same names as the live ones.
    $db->exec('CREATE VIEW `family_names` AS SELECT `fam_ID`, `fam_Name` FROM `family_fam`');
    $db->exec("CREATE TRIGGER `person_note` BEFORE UPDATE ON `person_per` FOR EACH ROW SET NEW.`per_Suffix` = IF(NEW.`per_Suffix` = '', NULL, NEW.`per_Suffix`)");
    // Two triggers on one event run in the order the live database set, which a put-back keeps.
    $db->exec("CREATE TRIGGER `family_second` BEFORE INSERT ON `family_fam` FOR EACH ROW SET NEW.`fam_Name` = CONCAT(NEW.`fam_Name`, '2')");
    $db->exec("CREATE TRIGGER `family_first` BEFORE INSERT ON `family_fam` FOR EACH ROW PRECEDES `family_second` SET NEW.`fam_Name` = CONCAT(NEW.`fam_Name`, '1')");
    $db->exec("UPDATE `family_fam` SET `fam_Address2` = 'C:\\\\' ORDER BY `fam_ID` LIMIT 1");
    (new Mysqldump($schemaDsn, $user, $password, BackupJob::DUMP_SETTINGS))->start("$dir/made.sql");
    $backup = "$dir/backup.sql";
    file_put_contents($backup, preg_replace('/DEFINER=`[^`]*`@`[^`]*`\s*/', '', file_get_contents("$dir/made.sql")));
    $backed = $snapshot($db, false);
    Assert::true(isset($backed['view family_names'], $backed['trigger person_note']));
    Assert::contains('number 1', $backed['trigger family_first']);
    $db->exec('CREATE TABLE `live_only` (`id` INT PRIMARY KEY) ENGINE=InnoDB');
    // A church's own trigger, created from a latin1 client under another database collation. A put-back
    // rebuilds it last, and the database defaults still come back after it.
    $session = $db->query('SELECT @@character_set_client, @@collation_connection, @@character_set_results')->fetch(PDO::FETCH_NUM);
    $restoreSession = $db->prepare('SET character_set_client = ?, collation_connection = ?, character_set_results = ?');
    [$defaultCharset, $defaultCollation] = $db->query('SELECT DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = DATABASE()')->fetch(PDO::FETCH_NUM);
    $db->exec("ALTER DATABASE `$schema` COLLATE utf8mb4_bin");
    $db->exec('SET NAMES latin1 COLLATE latin1_german1_ci');
    $db->exec(mb_convert_encoding("CREATE TRIGGER `person_umlaut` BEFORE UPDATE ON `person_per` FOR EACH ROW FOLLOWS `person_note` SET NEW.`per_Suffix` = IF(NEW.`per_LastName` = 'Müller', 'Sr.', NEW.`per_Suffix`)", 'Windows-1252', 'UTF-8'));
    $restoreSession->execute($session);
    $db->exec("ALTER DATABASE `$schema` CHARACTER SET $defaultCharset COLLATE $defaultCollation");
    $live = $snapshot($db);
    Assert::contains("number 2, latin1 latin1_german1_ci utf8mb4_bin: SET NEW.`per_Suffix` = IF(NEW.`per_LastName` = 'Müller'", $live['trigger person_umlaut']);

    $withCut = static fn (string $name, string $sql): string => file_put_contents("$dir/$name.sql", $sql) ? "$dir/$name.sql" : '';
    $dump = file_get_contents($backup);
    foreach ([
        'failing statement' => $withCut('failing', str_replace("\n-- Dump completed", "\nINSERT INTO `no_such_table` VALUES (1);\n-- Dump completed", $dump)),
        'no user accounts' => $withCut('no-users', preg_replace('/^INSERT INTO `user_usr` .*;$/m', '', $dump, -1, $removed)),
        'no settings' => $withCut('no-settings', preg_replace('/^INSERT INTO `config_cfg` .*;$/m', '', $dump, -1, $removedSettings)),
        'no version rows' => $withCut('no-version', preg_replace('/^INSERT INTO `version_ver` .*;$/m', '', $dump, -1, $removedVersions)),
        'no version table' => $withCut('no-version-table', str_replace("\n-- Dump completed", "\nDROP TABLE `version_ver`;\n-- Dump completed", $dump)),
        'no people' => $withCut('no-people', preg_replace('/^INSERT INTO `person_per` .*;$/m', '', $dump, -1, $removedPeople)),
        'changed database defaults' => $withCut('defaults', str_replace("\n-- Dump completed", "\nALTER DATABASE `$schema` CHARACTER SET latin1 COLLATE latin1_swedish_ci;\nINSERT INTO `no_such_table` VALUES (1);\n-- Dump completed", $dump)),
        'other character set' => $withCut('charset', str_replace("\n-- Dump completed", "\nSET NAMES koi8r;\nINSERT INTO `no_such_table` VALUES (1);\n-- Dump completed", $dump)),
    ] as $case => $file) {
        Assert::exception(fn () => $restoreSqlBackup($file), RestoreRolledBackException::class);
        Assert::same($live, $snapshot($db), $case);
    }
    Assert::same(1, $removed);
    Assert::true($removedSettings > 0);
    Assert::true($removedVersions > 0);
    Assert::same(1, $removedPeople);
    $person = (int) $db->query('SELECT MIN(`per_ID`) FROM `person_per`')->fetchColumn();
    $db->exec("UPDATE `person_per` SET `per_LastName` = 'Müller', `per_Suffix` = NULL WHERE `per_ID` = $person");
    Assert::same('Sr.', $db->query("SELECT `per_Suffix` FROM `person_per` WHERE `per_ID` = $person")->fetchColumn());
    $newer = Assert::exception(fn () => $restoreSqlBackup($withCut('newer', str_replace("\n-- Dump completed", "\nINSERT INTO `version_ver` (`ver_version`) VALUES ('99.0.0');\n-- Dump completed", $dump))), RestoreRolledBackException::class);
    Assert::type(RestoreNewerBackupException::class, $newer->getPrevious());
    Assert::same($live, $snapshot($db));

    // Under ANSI_QUOTES the server quotes constraint names with double quotes; a rollback still adds every one back.
    $db->exec("SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',ANSI_QUOTES')");
    Assert::exception(fn () => $restoreSqlBackup("$dir/failing.sql"), RestoreRolledBackException::class, 'Import failed%a%');
    $db->exec("SET SESSION sql_mode = REPLACE(@@SESSION.sql_mode, 'ANSI_QUOTES', '')");
    Assert::same($live, $snapshot($db), 'ANSI_QUOTES');

    // A trigger whose text a rollback could not send in its own character set stops the restore before anything moves.
    $db->exec('SET NAMES cp1251');
    $db->exec(mb_convert_encoding("CREATE TRIGGER `family_cyrillic` BEFORE UPDATE ON `family_fam` FOR EACH ROW SET NEW.`fam_City` = IF(NEW.`fam_City` = 'Киев', 'Kyiv', NEW.`fam_City`)", 'Windows-1251', 'UTF-8'));
    $restoreSession->execute($session);
    $withCyrillic = $snapshot($db);
    $refused = Assert::exception(fn () => $restoreSqlBackup("$dir/failing.sql"), RestoreRolledBackException::class, '%a%family_cyrillic was created with character set cp1251%a%');
    Assert::type(RestoreTriggerCharsetException::class, $refused->getPrevious());
    Assert::same($withCyrillic, $snapshot($db));
    $db->exec('DROP TRIGGER `family_cyrillic`');
    $db->exec('SET NAMES latin1');
    $db->exec("CREATE TRIGGER `family_kyiv` BEFORE UPDATE ON `family_fam` FOR EACH ROW SET NEW.`fam_City` = IF(NEW.`fam_City` = _utf8mb4'Киев', 'Kyiv', NEW.`fam_City`)");
    $restoreSession->execute($session);
    $withKyiv = $snapshot($db);
    Assert::exception(fn () => $restoreSqlBackup("$dir/failing.sql"), RestoreRolledBackException::class, '%a%family_kyiv was created with character set latin1%a%');
    Assert::same($withKyiv, $snapshot($db));
    $db->exec('DROP TRIGGER `family_kyiv`');

    // A dump that names the restore record is refused before anything moves.
    $journal = $withCut('journal', "DROP TABLE IF EXISTS `crmrb__state`;\nCREATE TABLE `crmrb__state` (`id` INT);\n" . $dump);
    Assert::exception(fn () => $restoreSqlBackup($journal), RestoreReservedNameException::class);
    Assert::same($live, $snapshot($db));

    // A dump that drops this database is refused before anything moves.
    $dropsDatabase = $withCut('drop-database', "DROP DATABASE IF EXISTS `$schema`;\nCREATE DATABASE `$schema`;\nUSE `$schema`;\n" . $dump);
    Assert::exception(fn () => $restoreSqlBackup($dropsDatabase), RestoreDatabaseStatementException::class);
    Assert::same($live, $snapshot($db));

    // The copies hold no foreign key, CHECK or trigger while the import runs. A put-back that finds
    // some of them back (a request stopped while it stripped them) rebuilds all of them, in order.
    $setAside = LiveSchemaSetAside::begin($db);
    Assert::same(0, (int) $db->query("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()")->fetchColumn());
    Assert::same(0, (int) $db->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_TYPE = 'FOREIGN KEY'")->fetchColumn());
    $db->exec("CREATE TRIGGER `family_second` BEFORE INSERT ON `crmrb_family_fam` FOR EACH ROW SET NEW.`fam_Name` = CONCAT(NEW.`fam_Name`, '2')");
    $setAside->putBack();
    Assert::same($live, $snapshot($db));

    // A put-back whose record is gone stops instead of reporting the previous database back.
    $setAside = LiveSchemaSetAside::begin($db);
    $db->exec('RENAME TABLE `crmrb__state` TO `held_state`');
    Assert::exception(fn () => $setAside->putBack(), RuntimeException::class, '%a%crmrb__state is missing');
    $db->exec('RENAME TABLE `held_state` TO `crmrb__state`');
    $setAside->putBack();
    Assert::same($live, $snapshot($db));

    // A live restore holds the rebuild lock: the next page load leaves it alone, however long it runs.
    $childScript = "$dir/child.php";
    file_put_contents($childScript, '<?php
require ' . var_export(APP_ROOT . '/vendor/autoload.php', true) . ';
(new ReflectionProperty(ChurchCRM\Utils\LoggerUtils::class, "appLogger"))->setValue(null, new Monolog\Logger("test", [new Monolog\Handler\NullHandler()]));
$container = Propel\Runtime\Propel::getServiceContainer();
$container->setAdapterClass("default", "mysql");
$manager = new Propel\Runtime\Connection\ConnectionManagerSingle("default");
$manager->setConfiguration(["dsn" => ' . var_export($schemaDsn, true) . ', "user" => ' . var_export($user, true) . ', "password" => ' . var_export($password, true) . ']);
$container->setConnectionManager($manager);
$container->setDefaultDatasource("default");
$db = Propel\Runtime\Propel::getConnection();
ChurchCRM\Utils\SchemaRebuildLock::acquire() || exit(2);
ChurchCRM\Backup\LiveSchemaSetAside::begin($db);
$db->exec("CREATE TABLE `person_per` (`per_ID` INT PRIMARY KEY) ENGINE=InnoDB");
echo "importing\n";
sleep(300);
');
    $child = proc_open([PHP_BINARY, $childScript], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    Assert::same("importing\n", fgets($pipes[1]));
    $whileImporting = $snapshot($db);
    Assert::false(LiveSchemaSetAside::recoverAbandoned());
    Assert::same($whileImporting, $snapshot($db));
    Assert::contains('crmrb__state', $setAsideNames($db));
    $refused = Assert::exception(fn () => BackupJob::dumpDatabase($schemaDsn, $user, $password, "$dir/during.sql"), RuntimeException::class);
    Assert::same(409, $refused->getCode());

    // The request dies: the server frees its lock with its connection, and the next page load puts the live schema back.
    proc_terminate($child, 9);
    proc_close($child);
    $child = null;
    $lockFree = $db->prepare('SELECT IS_USED_LOCK(?) IS NULL');
    for ($i = 0; $i < 100; $i++) {
        $lockFree->execute(['churchcrm-rebuild-' . substr(sha1($schema), 0, 40)]);
        if ((int) $lockFree->fetchColumn() === 1) {
            break;
        }
        usleep(100000);
    }
    // A backup before that page load finishes the restore first: it holds the previous database.
    BackupJob::dumpDatabase($schemaDsn, $user, $password, "$dir/abandoned.sql");
    $abandoned = file_get_contents("$dir/abandoned.sql");
    Assert::false(str_contains($abandoned, 'crmrb_'));
    Assert::contains('CREATE TABLE `live_only`', $abandoned);
    Assert::true(LiveSchemaSetAside::recoverAbandoned());
    Assert::same($live, $snapshot($db));
    Assert::same([], $setAsideNames($db));

    // A request that dies while it writes the record has moved nothing: the next page load keeps the live schema.
    $db->exec('CREATE TABLE `crmrb__state` (`id` INT AUTO_INCREMENT PRIMARY KEY, `kind` VARCHAR(16) NOT NULL, `tbl` VARCHAR(64) NOT NULL, `name` VARCHAR(64) NOT NULL, `definition` LONGTEXT NOT NULL, `sql_mode` TEXT NULL, `context` TEXT NULL) ENGINE=InnoDB');
    Assert::true(LiveSchemaSetAside::recoverAbandoned());
    Assert::same($live, $snapshot($db));
    // The same for a record an earlier version wrote, without the context column.
    $db->exec('CREATE TABLE `crmrb__state` (`id` INT AUTO_INCREMENT PRIMARY KEY, `kind` VARCHAR(16) NOT NULL, `tbl` VARCHAR(64) NOT NULL, `name` VARCHAR(64) NOT NULL, `definition` LONGTEXT NOT NULL, `sql_mode` TEXT NULL) ENGINE=InnoDB');
    $db->exec("INSERT INTO `crmrb__state` (`kind`, `tbl`, `name`, `definition`) VALUES ('ready', '', '', '')");
    Assert::true(LiveSchemaSetAside::recoverAbandoned());
    Assert::same($live, $snapshot($db));

    // A user that cannot move tables is stopped before anything changes.
    $missing = ['ALTER', 'DROP', 'CREATE', 'INSERT'];
    if (!$isMariaDb) {
        $missing[] = 'REFERENCES';
    }
    $admin->exec("CREATE USER '$restricted'@'%' IDENTIFIED BY '$restrictedPassword'");
    foreach ($missing as $privilege) {
        $grants = array_diff(['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'DROP', 'ALTER', 'INDEX', 'REFERENCES', 'LOCK TABLES', 'TRIGGER', 'CREATE VIEW', 'SHOW VIEW'], [$privilege]);
        $admin->exec("REVOKE ALL PRIVILEGES, GRANT OPTION FROM '$restricted'@'%'");
        $admin->exec('GRANT ' . implode(', ', $grants) . " ON `$schema`.* TO '$restricted'@'%'");
        $limited = new PDO($schemaDsn, $restricted, $restrictedPassword, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        Assert::exception(fn (): LiveSchemaSetAside => LiveSchemaSetAside::begin($limited), RestorePrivilegeException::class);
        $limited = null;
        Assert::same($live, $snapshot($db), "without $privilege");
    }

    // The live trigger's definer is the admin account, which this user may not name: put-back could not recreate it.
    $admin->exec("REVOKE ALL PRIVILEGES, GRANT OPTION FROM '$restricted'@'%'");
    $admin->exec("GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX, REFERENCES, LOCK TABLES, TRIGGER, CREATE VIEW, SHOW VIEW ON `$schema`.* TO '$restricted'@'%'");
    $limited = new PDO($schemaDsn, $restricted, $restrictedPassword, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $refusal = Assert::exception(fn (): LiveSchemaSetAside => LiveSchemaSetAside::begin($limited), RestorePrivilegeException::class);
    Assert::true((bool) preg_match('/\b(1227|1419)\b/', $refusal->getMessage()));
    $limited = null;
    Assert::same($live, $snapshot($db), 'trigger definer');

    // A good backup replaces the live schema, foreign key and CHECK names included.
    $restoreSqlBackup("$dir/backup.sql");
    Assert::same($backed, $snapshot($db, false));

    // A server that runs with NO_BACKSLASH_ESCAPES still restores a value ending in a backslash.
    $db->exec("SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',NO_BACKSLASH_ESCAPES')");
    $restoreSqlBackup($withCut('no-mode', preg_replace('/^.*SQL_MODE.*$/mi', '', $dump)));
    Assert::same($backed, $snapshot($db, false));
    Assert::same(1, (int) $db->query("SELECT COUNT(*) FROM `family_fam` WHERE `fam_Address2` = 'C:\\\\'")->fetchColumn());

    // A restore that stops after its commit mark keeps the restored database.
    $db->exec('CREATE TABLE `live_only` (`id` INT PRIMARY KEY) ENGINE=InnoDB');
    $setAside = LiveSchemaSetAside::begin($db);
    SQLUtils::sqlImport("$dir/backup.sql", $db);
    $setAside->confirmRestored(VersionUtils::getInstalledVersion());
    (new ReflectionMethod(LiveSchemaSetAside::class, 'mark'))->invoke($setAside, 'committed');
    Assert::contains('crmrb_live_only', $setAsideNames($db));
    Assert::true(LiveSchemaSetAside::recoverAbandoned());
    Assert::same($backed, $snapshot($db, false));
    // A put-back after the commit mark only cleans up: the imported database keeps its own defaults.
    $setAside = LiveSchemaSetAside::begin($db);
    SQLUtils::sqlImport("$dir/backup.sql", $db);
    $db->exec("ALTER DATABASE `$schema` COLLATE utf8mb4_unicode_ci");
    (new ReflectionMethod(LiveSchemaSetAside::class, 'mark'))->invoke($setAside, 'committed');
    Assert::exception(fn () => $setAside->putBack(), RuntimeException::class, '%a%already kept%a%');
    Assert::same([], $setAsideNames($db));
    Assert::same('utf8mb4 utf8mb4_unicode_ci', $snapshot($db, false)['database defaults']);
    [$backedCharset, $backedCollation] = explode(' ', $backed['database defaults']);
    $db->exec("ALTER DATABASE `$schema` CHARACTER SET $backedCharset COLLATE $backedCollation");
    Assert::same($backed, $snapshot($db, false));

    // A probe that stopped part way: backups leave its scratch tables out, and the next restore drops them.
    $before = $snapshot($db);
    $db->exec("CREATE TABLE `crmrb__probe` (`id` INT PRIMARY KEY) ENGINE=InnoDB COMMENT='ChurchCRM restore privilege probe'");
    $db->exec("CREATE TABLE `crmrb__probe_moved` (`id` INT PRIMARY KEY) ENGINE=InnoDB COMMENT='ChurchCRM restore privilege probe'");
    BackupJob::dumpDatabase($schemaDsn, $user, $password, "$dir/probe.sql");
    Assert::false(str_contains(file_get_contents("$dir/probe.sql"), 'crmrb_'));
    LiveSchemaSetAside::begin($db)->putBack();
    Assert::same($before, $snapshot($db));

    // A church table that only shares the probe's name stays in backups, and a restore refuses it untouched.
    $db->exec('CREATE TABLE `crmrb__probe` (`id` INT PRIMARY KEY) ENGINE=InnoDB');
    $db->exec('INSERT INTO `crmrb__probe` VALUES (7)');
    BackupJob::dumpDatabase($schemaDsn, $user, $password, "$dir/church-probe.sql");
    Assert::contains('CREATE TABLE `crmrb__probe`', file_get_contents("$dir/church-probe.sql"));
    $withChurchTable = $snapshot($db);
    Assert::exception(fn (): LiveSchemaSetAside => LiveSchemaSetAside::begin($db), RestoreReservedNameException::class);
    Assert::same($withChurchTable, $snapshot($db));
    Assert::same(7, (int) $db->query('SELECT `id` FROM `crmrb__probe`')->fetchColumn());
    $db->exec('DROP TABLE `crmrb__probe`');

    // A live table whose copy would take the record's name is refused before anything moves.
    $db->exec('CREATE TABLE `_state` (`id` INT PRIMARY KEY) ENGINE=InnoDB');
    $withStateTable = $snapshot($db);
    Assert::exception(fn (): LiveSchemaSetAside => LiveSchemaSetAside::begin($db), RestoreReservedNameException::class, '%a%: _state');
    Assert::same($withStateTable, $snapshot($db));
    $db->exec('DROP TABLE `_state`');

    // A backup holds back rebuilds, not page loads.
    $backupLock = 'churchcrm-backup-' . substr(sha1($schema), 0, 40);
    Assert::same(1, (int) $admin->query("SELECT GET_LOCK('$backupLock', 0)")->fetchColumn());
    Assert::false(SchemaRebuildLock::isHeld());
    Assert::false(SchemaRebuildLock::acquire());
    Assert::false(SchemaRebuildLock::isHeld());
    Assert::same(409, Assert::exception(fn () => BackupJob::dumpDatabase($schemaDsn, $user, $password, "$dir/second.sql"), RuntimeException::class)->getCode());
    $admin->query("SELECT RELEASE_LOCK('$backupLock')");

    // The importer reads a comment as a space, as the server does: cr/**/mrb__state is not the record's name.
    file_put_contents("$dir/split.sql", "DROP TABLE IF EXISTS cr/**/mrb__probe;\n");
    $db->exec('CREATE TABLE `crmrb__probe` (`id` INT PRIMARY KEY) ENGINE=InnoDB');
    Assert::exception(fn () => SQLUtils::sqlImport("$dir/split.sql", $db), SQLImportException::class);
    Assert::contains('crmrb__probe', $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN));
    $db->exec('DROP TABLE `crmrb__probe`');

    // The importer reads values with backslash escapes, and so does the server while it imports.
    $db->exec('CREATE TABLE `import_check` (`v` VARCHAR(16)) ENGINE=InnoDB');
    file_put_contents("$dir/no-escapes.sql", "SET SESSION sql_mode='NO_BACKSLASH_ESCAPES';\nSELECT 'a\\'; DROP TABLE import_check; SELECT \\'';\n");
    Assert::exception(fn () => SQLUtils::sqlImport("$dir/no-escapes.sql", $db), SQLImportException::class);
    file_put_contents("$dir/quoted-delimiter.sql", "DELIMITER '\nDROP TABLE import_check'\nDELIMITER ;\n");
    Assert::exception(fn () => SQLUtils::sqlImport("$dir/quoted-delimiter.sql", $db), SQLImportException::class);
    Assert::contains('import_check', $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN));
    $db->exec('DROP TABLE `import_check`');

    // Exports from mysqldump, mariadb-dump and phpMyAdmin load as they are, on a server that has their collations.
    $imported = [];
    foreach (glob(dirname(__DIR__, 2) . '/unit/Backup/fixtures/dumps/*-{default,databases,routines-events,create-database}.sql', GLOB_BRACE) as $path) {
        $sql = str_replace('`churchcrm`', "`$exports`", file_get_contents($path));
        preg_match_all('/COLLATE[ =]([a-z0-9_]+)/', $sql, $collations);
        foreach (array_unique($collations[1]) as $collation) {
            if ($admin->query("SHOW COLLATION LIKE '$collation'")->fetch() === false) {
                continue 2;
            }
        }
        $admin->exec("DROP DATABASE IF EXISTS `$exports`");
        $admin->exec("CREATE DATABASE `$exports`");
        $export = new PDO($dsn . ';dbname=' . $exports, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        file_put_contents("$dir/export.sql", $sql);
        SQLUtils::sqlImport("$dir/export.sql", $export);
        Assert::same("Rivera; it's -- not a comment", $export->query('SELECT f.name FROM person p JOIN family f ON f.id = p.family_id')->fetchColumn(), basename($path));
        $export = null;
        $imported[] = basename($path, '.sql');
    }
    Assert::true(count($imported) >= 9, implode(', ', $imported));

    // A record an earlier version wrote, with tables moved and no context column, puts its triggers back.
    $beforeLegacy = $snapshot($db, false);
    Assert::true(count(preg_grep('/^trigger /', array_keys($beforeLegacy))) > 0);
    $setAside = LiveSchemaSetAside::begin($db);
    $db->exec("DELETE FROM `crmrb__state` WHERE `kind` = 'database'");
    $db->exec('ALTER TABLE `crmrb__state` DROP COLUMN `context`');
    $setAside->putBack();
    Assert::same($beforeLegacy, $snapshot($db, false));

    // A database whose name is not ASCII gets its defaults and a latin1 trigger's context back.
    $admin->exec("CREATE DATABASE `$accented` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    $other = new PDO($dsn . ";dbname=$accented;charset=utf8mb4", $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $other->exec('CREATE TABLE `t` (`v` VARCHAR(8)) ENGINE=InnoDB');
    $other->exec("ALTER DATABASE `$accented` COLLATE utf8mb4_unicode_ci");
    $other->exec('SET NAMES latin1');
    $other->exec("CREATE TRIGGER `t_v` BEFORE INSERT ON `t` FOR EACH ROW SET NEW.`v` = UPPER(NEW.`v`)");
    $other->exec('SET NAMES utf8mb4');
    $other->exec("ALTER DATABASE `$accented` COLLATE utf8mb4_bin");
    $beforeAccented = $snapshot($other);
    $setAside = LiveSchemaSetAside::begin($other);
    $other->exec("ALTER DATABASE `$accented` CHARACTER SET latin1 COLLATE latin1_swedish_ci");
    // A trigger that will not come back leaves the record for the next page load, with the defaults put back.
    $replay = $other->query("SELECT `definition` FROM `crmrb__state` WHERE `kind` = 'trigger'")->fetchColumn();
    $other->exec("UPDATE `crmrb__state` SET `definition` = 'CREATE TRIGGER' WHERE `kind` = 'trigger'");
    Assert::exception(fn () => $setAside->putBack(), PDOException::class);
    Assert::same($beforeAccented['database defaults'], $snapshot($other)['database defaults']);
    $other->prepare("UPDATE `crmrb__state` SET `definition` = ? WHERE `kind` = 'trigger'")->execute([$replay]);
    $setAside->putBack();
    Assert::same($beforeAccented, $snapshot($other));
    $other = null;
} finally {
    if (is_resource($child)) {
        proc_terminate($child, 9);
        proc_close($child);
    }
    Propel::getServiceContainer()->closeConnections();
    $admin->exec("DROP USER IF EXISTS '$restricted'@'%'");
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
    $admin->exec("DROP DATABASE IF EXISTS `$accented`");
    $admin->exec("DROP DATABASE IF EXISTS `$scratch`");
    $admin->exec("DROP DATABASE IF EXISTS `$exports`");
    foreach (glob("$dir/*") as $file) {
        unlink($file);
    }
    rmdir($dir);
}
