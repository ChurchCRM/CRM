<?php

declare(strict_types=1);

use ChurchCRM\Utils\SQLUtils;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'do_not_email_test_' . bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

try {
    $connection = new PDO($dsn . ';dbname=' . $schema . ';charset=utf8mb4', $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport(dirname(__DIR__) . '/fixtures/Install-7.8.8.sql', $connection);

    $upgrade = static fn () => SQLUtils::sqlImport(APP_ROOT . '/mysql/upgrade/7.9.0-do-not-email.sql', $connection);
    $readSetting = static fn () => $connection->query(
        "SELECT cfg_value FROM config_cfg WHERE cfg_name = 'iDoNotEmailPropertyId'"
    )->fetchColumn();
    $readGeneralTypeIds = static fn (): array => $connection->query(
        "SELECT prt_ID FROM propertytype_prt WHERE prt_Class = 'p' AND prt_Name = 'General'"
    )->fetchAll(PDO::FETCH_COLUMN);
    $readProperties = static fn (): array => $connection->query(
        "SELECT * FROM property_pro WHERE pro_Class = 'p' AND pro_Name = 'Do Not Email' ORDER BY pro_ID"
    )->fetchAll(PDO::FETCH_ASSOC);
    $readUpgradeTables = static fn (): array => [
        'settings' => $connection->query('SELECT * FROM config_cfg ORDER BY cfg_name')->fetchAll(PDO::FETCH_ASSOC),
        'properties' => $connection->query('SELECT * FROM property_pro ORDER BY pro_ID')->fetchAll(PDO::FETCH_ASSOC),
        'types' => $connection->query('SELECT * FROM propertytype_prt ORDER BY prt_ID')->fetchAll(PDO::FETCH_ASSOC),
    ];
    $assertConfiguredProperty = static function (string $scenario) use ($readSetting, $readGeneralTypeIds, $readProperties): void {
        $properties = $readProperties();
        Assert::count(1, $properties, $scenario);
        Assert::same((string) $properties[0]['pro_ID'], $readSetting(), $scenario);
        Assert::same([$properties[0]['pro_prt_ID']], $readGeneralTypeIds(), $scenario);
    };

    $generalTypeIds = $readGeneralTypeIds();
    $upgrade();
    $assertConfiguredProperty('Creates a person property when the setting is missing');
    Assert::same($generalTypeIds, $readGeneralTypeIds(), 'Uses the existing General person property type');

    $connection->exec("UPDATE property_pro SET pro_Description = 'church-specific description' WHERE pro_Class = 'p' AND pro_Name = 'Do Not Email'");
    $connection->exec("DELETE FROM config_cfg WHERE cfg_name = 'iDoNotEmailPropertyId'");
    $existingProperties = $readProperties();
    $upgrade();
    Assert::same($existingProperties, $readProperties(), 'Preserves the existing Do Not Email property without duplicating it');
    Assert::same((string) $existingProperties[0]['pro_ID'], $readSetting(), 'Points the missing setting at the existing property');

    $connection->exec("DELETE FROM property_pro WHERE pro_Class = 'p' AND pro_Name = 'Do Not Email'");
    $connection->exec("UPDATE config_cfg SET cfg_value = '' WHERE cfg_name = 'iDoNotEmailPropertyId'");
    $upgrade();
    $assertConfiguredProperty('Creates a person property when the setting is empty');

    $connection->exec("DELETE FROM property_pro WHERE pro_Class = 'p' AND pro_Name = 'Do Not Email'");
    $connection->exec("UPDATE propertytype_prt SET prt_Name = 'Custom' WHERE prt_Class = 'p' AND prt_Name = 'General'");
    $connection->exec("UPDATE config_cfg SET cfg_value = '1' WHERE cfg_name = 'iDoNotEmailPropertyId'");
    $configured = $readUpgradeTables();
    $upgrade();
    Assert::same($configured, $readUpgradeTables(), 'An admin-configured property leaves every row in the three migration tables unchanged');

    $connection->exec("DELETE FROM config_cfg WHERE cfg_name = 'iDoNotEmailPropertyId'");
    $upgrade();
    $assertConfiguredProperty('Creates a General person property type and uses it for Do Not Email');

    $upgraded = $readUpgradeTables();
    $upgrade();
    Assert::same($upgraded, $readUpgradeTables(), 'A second run preserves the upgraded rows');
} finally {
    $connection = null;
    $admin->exec("DROP DATABASE `$schema`");
}
