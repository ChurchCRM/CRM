<?php

declare(strict_types=1);

use ChurchCRM\model\ChurchCRM\UserSetting;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\SQLUtils;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'ss_dates_test_' . bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$upgradePath = '/mysql/upgrade/7.9.0-user-sundayschool-dates.sql';
$columns = [
    'usr_CalStart' => UserSetting::SUNDAYSCHOOL_ATTENDANCE_FIRST_SUNDAY,
    'usr_CalEnd' => UserSetting::SUNDAYSCHOOL_ATTENDANCE_LAST_SUNDAY,
];
for ($i = 1; $i <= 8; $i++) {
    $columns["usr_CalNoSchool$i"] = UserSetting::SUNDAYSCHOOL_ATTENDANCE_NO_SCHOOL . $i;
}
// User 2 holds the edge cases: a date before 1900, a missing date and a zero date.
$legacyDates = [
    1 => ['2025-09-07', '2026-05-31', '2025-11-30', '2025-12-28', '2026-01-04', '2026-02-15', '2026-03-29', '2026-04-05', '2026-04-12', '2026-05-24'],
    2 => ['1899-12-31', null, '2024-10-13', '2024-11-24', '0000-00-00', '2024-12-29', '2025-01-05', '2025-02-16', '2025-03-30', '2025-04-20'],
];

try {
    // The connection the upgrader runs on (Bootstrapper::buildConnectionManagerConfig).
    $connection = new PDO($dsn . ';dbname=' . $schema . ';charset=utf8mb4', $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $connection->exec("SET sql_mode=(SELECT REPLACE(REPLACE(@@sql_mode,'ONLY_FULL_GROUP_BY',''),'NO_ZERO_DATE',''))");
    SQLUtils::sqlImport(dirname(__DIR__) . '/fixtures/Install-7.8.8.sql', $connection);
    $connection->exec("INSERT INTO version_ver (ver_version, ver_update_start, ver_update_end) VALUES ('7.8.8', NOW(), NOW())");

    $manifest = json_decode(file_get_contents(APP_ROOT . '/mysql/upgrade.json'), true, flags: JSON_THROW_ON_ERROR);
    $from788 = array_values(array_filter($manifest, static fn (array $block): bool => in_array('7.8.8', $block['versions'], true)));
    Assert::count(1, $from788);
    Assert::same('7.9.0', $from788[0]['dbVersion']);
    Assert::contains($upgradePath, $from788[0]['scripts']);

    $connection->exec("INSERT INTO user_usr (usr_per_ID, usr_UserName) VALUES (2, 'teacher')");
    $setDates = $connection->prepare('UPDATE user_usr SET ' . implode(', ', array_map(static fn (string $c): string => "$c = ?", array_keys($columns))) . ' WHERE usr_per_ID = ?');
    foreach ($legacyDates as $userId => $dates) {
        $setDates->execute([...$dates, $userId]);
    }
    Assert::same(
        array_combine(array_keys($columns), $legacyDates[2]),
        $connection->query('SELECT ' . implode(', ', array_keys($columns)) . ' FROM user_usr WHERE usr_per_ID = 2')->fetch(PDO::FETCH_ASSOC),
        'The 7.8.8 columns hold the seeded dates, including the zero date'
    );

    $addSetting = $connection->prepare('INSERT INTO user_settings (user_id, setting_name, setting_value) VALUES (?, ?, ?)');
    foreach ([1, 2] as $userId) {
        $addSetting->execute([$userId, 'ui.search.calendar.start', '2019-09-01']);
        $addSetting->execute([$userId, 'ui.search.calendar.end', '2020-06-01']);
    }
    $addSetting->execute([1, UserSetting::SUNDAYSCHOOL_ATTENDANCE_FIRST_SUNDAY, '2020-01-05']);
    $addSetting->execute([2, UserSetting::SUNDAYSCHOOL_ATTENDANCE_NO_SCHOOL . '4', '2021-03-07']);

    $settings = static function () use ($connection): array {
        $rows = $connection->query('SELECT user_id, setting_name, setting_value FROM user_settings ORDER BY user_id, setting_name')->fetchAll(PDO::FETCH_NUM);
        $byUser = [];
        foreach ($rows as [$userId, $name, $value]) {
            $byUser[(int) $userId][$name] = $value;
        }
        foreach ($byUser as &$userSettings) {
            ksort($userSettings);
        }
        unset($userSettings);
        return $byUser;
    };
    $legacyColumns = static fn (): array => $connection->query(
        "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_usr' AND COLUMN_NAME LIKE 'usr\\_Cal%'"
    )->fetchAll(PDO::FETCH_COLUMN);
    $upgrade = static fn () => SQLUtils::sqlImport(APP_ROOT . $upgradePath, $connection);

    $expected = [1 => ['ui.style' => 'auto'], 2 => []];
    foreach ($legacyDates as $userId => $dates) {
        foreach (array_values($columns) as $index => $name) {
            if ($dates[$index] !== null && $dates[$index] !== '0000-00-00') {
                $expected[$userId][$name] = $dates[$index];
            }
        }
        ksort($expected[$userId]);
    }

    $upgrade();
    Assert::same($expected, $settings());
    Assert::same('2025-09-07', $settings()[1][UserSetting::SUNDAYSCHOOL_ATTENDANCE_FIRST_SUNDAY], 'The live column wins over a conflicting destination key');
    Assert::same('2024-12-29', $settings()[2][UserSetting::SUNDAYSCHOOL_ATTENDANCE_NO_SCHOOL . '4'], 'The live column wins over a conflicting destination key');
    Assert::same([], $legacyColumns());
    foreach ($expected as $userSettings) {
        foreach ($userSettings as $name => $value) {
            if (str_starts_with($name, 'sundayschool.attendance.')) {
                Assert::same($value, DateTimeUtils::parseIsoDate($value, UserSetting::SUNDAYSCHOOL_ATTENDANCE_MIN_YEAR), "The attendance sheet reads $name");
            }
        }
    }

    $upgrade();
    Assert::same($expected, $settings(), 'Running the script again keeps the copied dates');

    $connection->prepare('UPDATE user_settings SET setting_value = ? WHERE user_id = 2 AND setting_name = ?')
        ->execute(['2026-09-13', UserSetting::SUNDAYSCHOOL_ATTENDANCE_FIRST_SUNDAY]);
    $expected[2][UserSetting::SUNDAYSCHOOL_ATTENDANCE_FIRST_SUNDAY] = '2026-09-13';
    $upgrade();
    Assert::same($expected, $settings(), 'Running the script again keeps a date saved after the upgrade');
} finally {
    $connection = null;
    $admin->exec("DROP DATABASE `$schema`");
}
