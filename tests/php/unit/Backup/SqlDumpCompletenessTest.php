<?php

declare(strict_types=1);

use ChurchCRM\Backup\GzipFile;
use ChurchCRM\Backup\IncompleteBackupException;
use ChurchCRM\Backup\RestoreDatabaseStatementException;
use ChurchCRM\Backup\RestoreReservedNameException;
use ChurchCRM\Backup\SqlDumpCompleteness;
use Tester\Assert;

require_once dirname(__DIR__, 2) . '/bootstrap.php';

$fixtures = dirname(__DIR__, 4) . '/cypress/fixtures/upgrade';
$dir = sys_get_temp_dir() . '/crm-sql-complete-' . bin2hex(random_bytes(6));
mkdir($dir, 0700);

$check = static function (string $sql) use ($dir): ?string {
    $path = "$dir/dump.sql";
    file_put_contents($path, $sql);
    try {
        SqlDumpCompleteness::assertComplete($path);

        return null;
    } catch (IncompleteBackupException $e) {
        return $e->getMessage();
    }
};

try {
    // ChurchCRM backups with the mysqldump-php footer, and a ChurchInfo 1.x dump with neither header nor footer
    foreach (['churchcrm-2.10.4.sql', 'churchcrm-5.17.0.sql', 'churchcrm-6.0.0.sql', 'churchinfo-1.3.1.sql'] as $fixture) {
        Assert::null($check(file_get_contents("$fixtures/$fixture")), $fixture);
    }

    $ours = file_get_contents("$fixtures/churchcrm-6.0.0.sql");
    $cutAtStatement = substr($ours, 0, strrpos(substr($ours, 0, intdiv(strlen($ours), 2)), ";\n") + 2);
    Assert::contains('no "-- Dump completed" footer', $check($cutAtStatement));
    Assert::notNull($check(substr($ours, 0, (int) (strlen($ours) * 0.6))));
    Assert::null($check("\xEF\xBB\xBF-- MySQL dump 10.13  Distrib 8.0.36\nCREATE TABLE t (a int);\n-- Dump completed on 2026-01-01 10:00:00\r\n"));
    Assert::contains('footer', $check("-- MariaDB dump 10.19\nCREATE TABLE t (a int);\n"));

    $phpMyAdmin = "-- phpMyAdmin SQL Dump\n-- version 5.2.1\n\nSET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";\n"
        . "CREATE TABLE `t` (`a` text);\nINSERT INTO `t` VALUES ('it\\'s'), ('two '' quotes'), ('-- not a comment'), ('/* nor this */');\n"
        . "/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;\nCOMMIT;\n-- trailing comment without newline";
    Assert::null($check($phpMyAdmin));
    Assert::null($check("SELECT 5--'a\n';"), 'two dashes without a space are a minus sign');

    foreach ([
        ['quoted string', "INSERT INTO t VALUES ('cut off"],
        ['quoted string', "INSERT INTO t VALUES ('ends on an escape\\"],
        ['double-quoted string', 'INSERT INTO t VALUES ("cut off'],
        ['quoted name', 'CREATE TABLE `cut'],
        ['block comment', "/* never closed\nCREATE TABLE t (a int);"],
        ['block comment', "/*!40101 SET NAMES utf8mb4;\n"],
    ] as [$state, $sql]) {
        Assert::contains("ends inside a $state", $check($sql));
    }

    // A token that starts 1, 2 or 3 bytes before the one-megabyte read boundary
    $across = static fn (string $before, string $token, string $after, int $shift): string => $before . str_repeat(' ', 1048576 - $shift - strlen($before)) . $token . $after;
    foreach ([1, 2, 3] as $shift) {
        Assert::null($check($across('', "-- it's", "\n;", $shift)), "line comment, shift $shift");
        Assert::null($check($across('', "/* it's */", ';', $shift)), "block comment opening, shift $shift");
        Assert::null($check($across('/* x', "*/", " 'a';", $shift)), "block comment closing, shift $shift");
        Assert::null($check($across("SELECT 'a", "\\'", "b';", $shift)), "escaped quote, shift $shift");
        Assert::contains('block comment', $check($across('/*', '*', '', $shift)));
    }

    // A dump that drops this database, leaves it, or names the restore record, in its statements:
    // values and comments do not count, version comments run on the server and do.
    $safety = static function (string $sql) use ($dir): ?string {
        file_put_contents("$dir/safety.sql", $sql);
        try {
            SqlDumpCompleteness::assertSafeToImport("$dir/safety.sql", 'churchcrm');

            return null;
        } catch (RestoreReservedNameException) {
            return 'reserved';
        } catch (RestoreDatabaseStatementException $e) {
            return $e->getMessage();
        }
    };
    foreach (['churchcrm-2.10.4.sql', 'churchcrm-5.17.0.sql', 'churchcrm-6.0.0.sql', 'churchinfo-1.3.1.sql'] as $fixture) {
        Assert::null($safety(file_get_contents("$fixtures/$fixture")), $fixture);
    }
    foreach ([
        "/*M!999999\\- enable the sandbox mode */\n-- MariaDB dump 10.19\nCREATE DATABASE /*!32312 IF NOT EXISTS*/ `churchcrm`;\nUSE `churchcrm`;\n",
        "USE churchcrm;\nSELECT * FROM t USE INDEX (i);\nDROP TABLE IF EXISTS `t`;\n",
        "INSERT INTO `note_nte` VALUES ('DROP DATABASE churchcrm; USE other; crmrb__state');\n",
        "-- crmrb__state, DROP DATABASE churchcrm\n/* USE other; crmrb_x */\n# CREATE DATABASE other\nSELECT 1;\n",
        "INSERT INTO `t` (`prepare`, `call`) VALUES ('PREPARE s FROM @x', 'CALL p()', 'EXECUTE IMMEDIATE x');\n",
        "CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`%` SQL SECURITY DEFINER VIEW `v` AS SELECT `event` FROM `t`;\n",
        "ALTER TABLE `t` DROP FOREIGN KEY `fk`, ADD CONSTRAINT `fk` FOREIGN KEY (`a`) REFERENCES `p` (`id`);\n",
        "ALTER DATABASE `churchcrm` CHARACTER SET utf8mb4;\nCREATE TABLE `orders_crmrb_x` (`a` INT);\n",
        "DELIMITER ;;\n/*!50003 CREATE TRIGGER `t_bi` BEFORE INSERT ON `t` FOR EACH ROW SET NEW.a = 1 */;;\nDELIMITER ;\n",
        "USE /*!50000*/ churchcrm;\n",
    ] as $sql) {
        Assert::null($safety($sql), $sql);
    }
    foreach ([
        "DROP DATABASE IF EXISTS `churchcrm`;\nCREATE DATABASE `churchcrm`;\n" => 'DROP DATABASE',
        'drop schema other;' => 'DROP SCHEMA',
        "DROP /* the whole thing */ DATABASE `churchcrm`;" => 'DROP DATABASE',
        "/*!40000 DROP DATABASE `churchcrm` */;" => 'DROP DATABASE',
        "CREATE DATABASE /*!32312 IF NOT EXISTS*/ `other`;" => 'CREATE DATABASE other',
        'USE 123churchcrm;' => 'USE 123churchcrm',
        'USE /*!50000*/123churchcrm;' => 'USE 123churchcrm',
        "DELIMITER '\nDROP TABLE crmrb__state'\nDELIMITER ;\nSELECT * FROM restore_missing;\n" => 'DELIMITER set to a quote',
        "DELIMITER \"\nDROP TABLE crmrb__state\"\nDELIMITER ;\n" => 'DELIMITER set to a quote',
        'CREATE DATABASE 123churchcrm;' => 'CREATE DATABASE 123churchcrm',
        '/*M!100100DROP DATABASE churchcrm*/;' => 'DROP DATABASE',
        'USE `other`;' => 'USE other',
        'USE "other";' => 'USE other',
        'USE ChurchCRM;' => 'USE ChurchCRM',
        '/*!50000DROP DATABASE churchcrm*/;' => 'DROP DATABASE',
        'CREATE OR REPLACE DATABASE churchcrm;' => 'CREATE OR REPLACE DATABASE',
        "DELIMITER ;;\nCREATE DEFINER=`root`@`%` PROCEDURE `p`() BEGIN END ;;\nDELIMITER ;\n" => 'CREATE PROCEDURE',
        '/*!50106 CREATE*/ /*!50117 DEFINER=`root`@`localhost`*/ /*!50106 EVENT `e` ON SCHEDULE EVERY 1 DAY DO DELETE FROM `t` */;;' => 'CREATE EVENT',
        'DROP FUNCTION IF EXISTS `f`;' => 'DROP FUNCTION',
        "SET @s = 'DROP TABLE crmrb__state';\nPREPARE s FROM @s;\nEXECUTE s;\n" => 'PREPARE',
        "EXECUTE IMMEDIATE 'DROP TABLE crmrb__state';" => 'EXECUTE IMMEDIATE',
        'CALL `cleanup`();' => 'CALL',
    ] as $sql => $statement) {
        Assert::contains("runs $statement:", (string) $safety($sql), $sql);
    }
    // Real exports: mysqldump 8.4 and mariadb-dump 10.11 and 11.8 with common options, and phpMyAdmin 5.2.3
    // (Quick; Custom with CREATE DATABASE / USE, for this and another database; gzip).
    // Each refusal names what to change in the export.
    GzipFile::decompress(__DIR__ . '/fixtures/dumps/phpmyadmin-gzip.sql.gz', "$dir/phpmyadmin-gzip.sql");
    $dumps = [...glob(__DIR__ . '/fixtures/dumps/*.sql'), "$dir/phpmyadmin-gzip.sql"];
    Assert::count(22, $dumps);
    // Every tool's export cut between statements, after data has started, is refused.
    // mariadb-dump opens with its sandbox line before the "-- MariaDB dump" header.
    Assert::true(str_starts_with(file_get_contents(__DIR__ . '/fixtures/dumps/mariadb118-default.sql'), '/*M!999999'));
    foreach ([...$dumps, "$fixtures/churchcrm-6.0.0.sql"] as $path) {
        $sql = file_get_contents($path);
        Assert::null($check($sql), basename($path));
        $cut = substr($sql, 0, strpos($sql, ";\n", strpos($sql, 'INSERT INTO')) + 2);
        Assert::contains(str_contains($sql, 'phpMyAdmin') ? 'does not end with' : 'footer', (string) $check($cut), basename($path));
    }
    foreach ($dumps as $path) {
        $name = basename($path, '.sql');
        $expected = match (true) {
            str_ends_with($name, '-add-drop-database') => RestoreDatabaseStatementException::REPLACES_DATABASE,
            str_ends_with($name, '-other-database') => RestoreDatabaseStatementException::OTHER_DATABASE,
            str_ends_with($name, '-has-routines') => RestoreDatabaseStatementException::ROUTINES,
            default => null,
        };
        SqlDumpCompleteness::assertComplete($path);
        try {
            SqlDumpCompleteness::assertSafeToImport($path, 'churchcrm');
            Assert::null($expected, $name);
        } catch (RestoreDatabaseStatementException $e) {
            Assert::same($expected, $e->kind, $name);
            if ($expected === RestoreDatabaseStatementException::OTHER_DATABASE) {
                Assert::same(['oldchurch', 'churchcrm'], [$e->backupDatabase, $e->liveDatabase], $name);
            }
        }
    }

    Assert::same('reserved', $safety("-- phpMyAdmin SQL Dump\nDROP TABLE IF EXISTS `crmrb__state`;\nCREATE TABLE `crmrb__state` ("));
    Assert::same('reserved', $safety('RENAME TABLE `CRMRB_person_per` TO `person_per`;'));
    Assert::same('reserved', $safety("/*!40000 ALTER TABLE crmrb_person_per DISABLE KEYS */;"));
    foreach ([1, 3, 5] as $shift) {
        Assert::same('reserved', $safety($across('', 'crmrb_', 'x;', $shift)), "across the boundary, shift $shift");
        Assert::contains('runs DROP DATABASE:', (string) $safety($across('', 'DROP DATA', 'BASE x;', $shift)), "across the boundary, shift $shift");
        Assert::contains('runs USE other:', (string) $safety($across('', '/*M!100000 USE other */', ';', $shift)), "version comment across the boundary, shift $shift");
    }
} finally {
    foreach (glob("$dir/*") as $file) {
        unlink($file);
    }
    rmdir($dir);
}
