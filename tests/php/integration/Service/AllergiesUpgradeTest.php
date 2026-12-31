<?php

declare(strict_types=1);

use ChurchCRM\Utils\SQLUtils;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'allergies_test_' . bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

try {
    $connection = new PDO($dsn . ';dbname=' . $schema . ';charset=utf8mb4', $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport(dirname(__DIR__) . '/fixtures/Install-7.8.8.sql', $connection);

    $upgrade = static fn () => SQLUtils::sqlImport(APP_ROOT . '/mysql/upgrade/7.10.0-allergies.sql', $connection);
    $readSetting = static fn () => $connection->query(
        "SELECT cfg_value FROM config_cfg WHERE cfg_name = 'iAllergiesPropertyId'"
    )->fetchColumn();
    $readGeneralTypeIds = static fn (): array => $connection->query(
        "SELECT prt_ID FROM propertytype_prt WHERE prt_Class = 'p' AND prt_Name = 'General'"
    )->fetchAll(PDO::FETCH_COLUMN);
    $readProperties = static fn (): array => $connection->query(
        "SELECT * FROM property_pro WHERE pro_Class = 'p' AND pro_Name = 'Allergies' ORDER BY pro_ID"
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
    $assertConfiguredProperty('Creates an Allergies person property when the setting is missing');
    Assert::same($generalTypeIds, $readGeneralTypeIds(), 'Uses the existing General person property type');

    // Preserve an existing Allergies property and its recorded answers.
    $existingProperties = $readProperties();
    $allergiesId = (int) $existingProperties[0]['pro_ID'];
    $connection->exec("INSERT INTO record2property_r2p (r2p_pro_ID, r2p_record_ID, r2p_Value) VALUES ($allergiesId, 1, 'Peanuts')");
    $connection->exec("DELETE FROM config_cfg WHERE cfg_name = 'iAllergiesPropertyId'");
    $upgrade();
    Assert::same($existingProperties, $readProperties(), 'Preserves the existing Allergies property without duplicating it');
    Assert::same((string) $allergiesId, $readSetting(), 'Points the missing setting at the existing Allergies property');
    $recordedAnswer = $connection->query("SELECT r2p_Value FROM record2property_r2p WHERE r2p_pro_ID = $allergiesId AND r2p_record_ID = 1")->fetchColumn();
    Assert::same('Peanuts', $recordedAnswer, 'Preserves recorded allergy answers');

    // An admin-configured property leaves every row unchanged.
    $connection->exec("DELETE FROM record2property_r2p WHERE r2p_pro_ID = $allergiesId");
    $connection->exec("DELETE FROM property_pro WHERE pro_Class = 'p' AND pro_Name = 'Allergies'");
    $connection->exec("UPDATE propertytype_prt SET prt_Name = 'Custom' WHERE prt_Class = 'p' AND prt_Name = 'General'");
    $connection->exec("UPDATE config_cfg SET cfg_value = '1' WHERE cfg_name = 'iAllergiesPropertyId'");
    $configured = $readUpgradeTables();
    $upgrade();
    Assert::same($configured, $readUpgradeTables(), 'An admin-configured property leaves every row unchanged');

    $connection->exec("DELETE FROM config_cfg WHERE cfg_name = 'iAllergiesPropertyId'");
    $upgrade();
    $assertConfiguredProperty('Creates a General person property type and uses it for Allergies');

    $upgraded = $readUpgradeTables();
    $upgrade();
    Assert::same($upgraded, $readUpgradeTables(), 'A second run preserves the upgraded rows');
} finally {
    $connection = null;
    $admin->exec("DROP DATABASE `$schema`");
}
