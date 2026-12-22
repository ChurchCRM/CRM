<?php

declare(strict_types=1);

use ChurchCRM\Backup\IncompleteBackupException;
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

    // A dump that names the restore record or its copies, in any letter case, also across the read boundary
    $reserved = static function (string $sql) use ($dir): bool {
        file_put_contents("$dir/reserved.sql", $sql);
        try {
            SqlDumpCompleteness::assertNoReservedNames("$dir/reserved.sql");

            return false;
        } catch (RestoreReservedNameException) {
            return true;
        }
    };
    Assert::false($reserved($ours));
    Assert::true($reserved("-- phpMyAdmin SQL Dump\nDROP TABLE IF EXISTS `crmrb__state`;\nCREATE TABLE `crmrb__state` ("));
    Assert::true($reserved('RENAME TABLE `CRMRB_person_per` TO `person_per`;'));
    foreach ([1, 3, 5] as $shift) {
        Assert::true($reserved($across('', 'crmrb_', 'x', $shift)), "across the boundary, shift $shift");
    }
} finally {
    foreach (glob("$dir/*") as $file) {
        unlink($file);
    }
    rmdir($dir);
}
