<?php

declare(strict_types=1);

use ChurchCRM\Utils\SQLUtils;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

// mariadb-dump 11.x ends lines with /*M!100616 … */; which the importer strips down to an empty statement.
$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'mariadb_dump_' . bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

try {
    $db = new PDO($dsn . ';dbname=' . $schema . ';charset=utf8mb4', $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $dump = dirname(__DIR__) . '/fixtures/mariadb-dump-11.8.sql';
    Assert::contains("/*M!100616 SET @OLD_NOTE_VERBOSITY=@@NOTE_VERBOSITY, NOTE_VERBOSITY=0 */;\n", file_get_contents($dump));

    SQLUtils::sqlImport($dump, $db);

    Assert::same(['family', 'person'], $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN));
    Assert::same("Rivera; it's -- not a comment", $db->query('SELECT `name` FROM `family` WHERE `id` = 1')->fetchColumn());
    Assert::same(1, (int) $db->query('SELECT COUNT(*) FROM `person`')->fetchColumn());
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
