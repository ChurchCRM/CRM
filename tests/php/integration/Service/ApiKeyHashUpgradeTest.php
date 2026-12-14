<?php

declare(strict_types=1);

use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Utils\SQLUtils;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'api_key_hash_test_' . bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$upgradePath = '/mysql/upgrade/7.9.0-api-key-hash.sql';
$plainKey = 'abcdefgh1234567890PlainKeyFromBefore7.9.0';

try {
    $connection = new PDO($dsn . ';dbname=' . $schema . ';charset=utf8mb4', $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $connection->exec("SET sql_mode=(SELECT REPLACE(REPLACE(@@sql_mode,'ONLY_FULL_GROUP_BY',''),'NO_ZERO_DATE',''))");
    SQLUtils::sqlImport(dirname(__DIR__) . '/fixtures/Install-7.8.8.sql', $connection);

    $manifest = json_decode(file_get_contents(APP_ROOT . '/mysql/upgrade.json'), true, flags: JSON_THROW_ON_ERROR);
    $from788 = array_values(array_filter($manifest, static fn (array $block): bool => in_array('7.8.8', $block['versions'], true)));
    Assert::count(1, $from788);
    Assert::contains($upgradePath, $from788[0]['scripts']);

    Assert::same(0, (int) $connection->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_usr' AND COLUMN_NAME = 'usr_apiKeyPrefix'")->fetchColumn(), '7.8.8 has no prefix column');

    $connection->exec("INSERT INTO user_usr (usr_per_ID, usr_UserName, usr_apiKey) VALUES (2, 'keyed', " . $connection->quote($plainKey) . ')');
    $connection->exec("INSERT INTO user_usr (usr_per_ID, usr_UserName, usr_apiKey) VALUES (3, 'keyless', NULL)");

    $rows = static fn (): array => $connection->query('SELECT usr_per_ID, usr_apiKey, usr_apiKeyPrefix FROM user_usr WHERE usr_per_ID IN (2, 3) ORDER BY usr_per_ID')->fetchAll(PDO::FETCH_ASSOC);
    $upgrade = static fn () => SQLUtils::sqlImport(APP_ROOT . $upgradePath, $connection);

    $upgrade();
    $upgraded = $rows();
    Assert::same(hash('sha256', $plainKey), $upgraded[0]['usr_apiKey'], 'The stored key is the SHA-256 of the old plain key');
    Assert::same('abcdefgh', $upgraded[0]['usr_apiKeyPrefix'], 'The prefix is the first 8 characters of the old key');
    Assert::same(User::hashApiKey($plainKey), $upgraded[0]['usr_apiKey'], 'The stored key is what the application computes when it authenticates the old key');
    Assert::null($upgraded[1]['usr_apiKey'], 'A user without a key still has none');
    Assert::null($upgraded[1]['usr_apiKeyPrefix'], 'A user without a key has no prefix');

    $upgrade();
    Assert::same($upgraded, $rows(), 'Running the script again changes nothing');
} finally {
    $connection = null;
    $admin->exec("DROP DATABASE `$schema`");
}
