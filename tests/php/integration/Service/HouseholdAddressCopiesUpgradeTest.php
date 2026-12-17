<?php

declare(strict_types=1);

use ChurchCRM\Utils\SQLUtils;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'household_address_test_' . bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

try {
    $connection = new PDO($dsn . ';dbname=' . $schema . ';charset=utf8mb4', $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport(dirname(__DIR__) . '/fixtures/Install-7.8.8.sql', $connection);

    $connection->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_Address1, fam_Address2, fam_City, fam_State, fam_Zip, fam_Country, fam_HomePhone, fam_DateEntered)
        VALUES (100, 'Household', '12 Oak St', '', 'Springfield', 'IL', '62701', 'US', '555-0100', NOW())");
    $connection->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_fam_ID, per_fmr_ID, per_DateEntered,
        per_Address1, per_Address2, per_City, per_State, per_Zip, per_Country, per_HomePhone)
        VALUES
        (201, 'Pat', 'Household', 100, 1, NOW(), '12 Oak St', '', 'Springfield', 'IL', '62701', 'US', '555-0100'),
        (202, 'Sam', 'Household', 100, 2, NOW(), '9 Dorm Rd', NULL, 'Champaign', 'IL', '61820', NULL, '555-0199'),
        (203, 'Kim', 'Household', 100, 3, NOW(), NULL, NULL, NULL, NULL, NULL, NULL, '555-0100')");

    $read = static fn (int $id): array => $connection->query(
        "SELECT per_Address1, per_Address2, per_City, per_State, per_Zip, per_Country, per_HomePhone FROM person_per WHERE per_ID = $id"
    )->fetch(PDO::FETCH_ASSOC);
    $upgrade = static fn () => SQLUtils::sqlImport(APP_ROOT . '/mysql/upgrade/7.9.1-household-address-copies.sql', $connection);

    $upgrade();

    Assert::same(
        ['per_Address1' => null, 'per_Address2' => null, 'per_City' => null, 'per_State' => null, 'per_Zip' => null, 'per_Country' => null, 'per_HomePhone' => null],
        $read(201),
        'Clears a member whose values equal the household and whose blanks were already empty'
    );
    Assert::same(
        ['per_Address1' => '9 Dorm Rd', 'per_Address2' => null, 'per_City' => 'Champaign', 'per_State' => 'IL', 'per_Zip' => '61820', 'per_Country' => null, 'per_HomePhone' => '555-0199'],
        $read(202),
        'Keeps a member whose address differs from the household'
    );
    Assert::same(null, $read(203)['per_HomePhone'], 'Clears a home phone that equals the household phone');
    Assert::same(
        '12 Oak St',
        $connection->query('SELECT fam_Address1 FROM family_fam WHERE fam_ID = 100')->fetchColumn(),
        'Never writes the family address onto the member'
    );

    $upgraded = [$read(201), $read(202), $read(203)];
    $upgrade();
    Assert::same($upgraded, [$read(201), $read(202), $read(203)], 'A second run leaves every row unchanged');
} finally {
    $connection = null;
    $admin->exec("DROP DATABASE `$schema`");
}
