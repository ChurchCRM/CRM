<?php

declare(strict_types=1);

use ChurchCRM\Utils\SQLUtils;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

$steps = json_decode((string) file_get_contents(APP_ROOT . '/mysql/upgrade.json'), true, 512, JSON_THROW_ON_ERROR);
Assert::contains('/mysql/upgrade/7.10.0-timeline-event.sql', $steps['current']['scripts']);
Assert::same('7.10.0', $steps['current']['dbVersion']);

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'timeline_event_upgrade_test_' . bin2hex(random_bytes(6));
$freshSchema = 'timeline_event_fresh_test_' . bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$admin->exec("CREATE DATABASE `$freshSchema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

try {
    $connection = new PDO($dsn . ';dbname=' . $schema . ';charset=utf8mb4', $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport(dirname(__DIR__) . '/fixtures/Install-7.8.8.sql', $connection);

    $connection->exec("INSERT INTO family_fam (fam_ID, fam_Name, fam_DateEntered) VALUES (10, 'Test Family', '2025-01-01 00:00:00')");
    $connection->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_fam_ID, per_DateEntered) VALUES (20, 'Pat', 'Test', 10, '2025-01-01 00:00:00')");

    $connection->exec(
        "INSERT INTO note_nte (nte_ID, nte_per_ID, nte_fam_ID, nte_Private, nte_Text, nte_DateEntered, nte_DateLastEdited, nte_EnteredBy, nte_EditedBy, nte_Type) VALUES
            (1, 0, 10, 0, 'Created', '2025-01-01 00:00:00', '2025-01-02 03:04:05', 1, 0, 'create'),
            (2, 20, 0, 0, 'Profile Image uploaded', '2025-02-01 10:00:00', NULL, 1, 0, 'photo'),
            (3, 0, 10, 0, 'Public merge summary', '2025-03-01 12:00:00', NULL, 1, 0, 'merge'),
            (4, 0, 10, 1, 'Pledges and payments: 2', '2025-03-01 12:00:01', NULL, 1, 0, 'merge'),
            (5, 20, 0, 20, 'Pledges and payments credited to this person: 3', '2025-03-02 12:00:00', NULL, 1, 0, 'merge'),
            (6, 20, 0, 0, '<p>Public staff note</p>', '2025-04-01 09:00:00', NULL, 1, 0, 'note'),
            (7, 20, 0, 1, '<p>Private pastoral note</p>', '2025-04-02 09:00:00', NULL, 1, 0, 'note'),
            (8, 20, 0, 0, '<p>Legacy untyped note</p>', '2025-04-03 09:00:00', NULL, 1, 0, NULL),
            (9, 20, 0, 1, '<p>Legacy prayer request</p>', '2025-04-04 09:00:00', NULL, 1, 0, 'prayer')"
    );

    $upgrade = static fn () => SQLUtils::sqlImport(APP_ROOT . '/mysql/upgrade/7.10.0-timeline-event.sql', $connection);
    $upgrade();

    // Only the 5 known audit rows moved into timeline_event.
    $events = $connection->query('SELECT tev_per_ID, tev_fam_ID, tev_Type, tev_Actor, tev_Restricted, tev_Text, tev_OccurredAt FROM timeline_event ORDER BY tev_ID')->fetchAll(PDO::FETCH_ASSOC);
    Assert::same(5, count($events));

    Assert::same([
        'tev_per_ID' => null,
        'tev_fam_ID' => 10,
        'tev_Type' => 'create',
        'tev_Actor' => 1,
        'tev_Restricted' => 0,
        'tev_Text' => 'Created',
        'tev_OccurredAt' => '2025-01-02 03:04:05',
    ], [
        'tev_per_ID' => $events[0]['tev_per_ID'] === null ? null : (int) $events[0]['tev_per_ID'],
        'tev_fam_ID' => $events[0]['tev_fam_ID'] === null ? null : (int) $events[0]['tev_fam_ID'],
        'tev_Type' => $events[0]['tev_Type'],
        'tev_Actor' => (int) $events[0]['tev_Actor'],
        'tev_Restricted' => (int) $events[0]['tev_Restricted'],
        'tev_Text' => $events[0]['tev_Text'],
        'tev_OccurredAt' => $events[0]['tev_OccurredAt'],
    ]);

    Assert::same(0, (int) $events[2]['tev_Restricted'], 'public merge stays unrestricted');
    Assert::same(1, (int) $events[3]['tev_Restricted'], 'private family merge stays restricted');
    Assert::same(1, (int) $events[4]['tev_Restricted'], 'private person merge stays restricted');

    // User notes, untyped rows, and legacy pastoral categories stay in note_nte.
    $remainingIds = array_map(intval(...), $connection->query('SELECT nte_ID FROM note_nte ORDER BY nte_ID')->fetchAll(PDO::FETCH_COLUMN));
    Assert::same([6, 7, 8, 9], $remainingIds);

    // Re-running the upgrade script is idempotent.
    $tableBefore = (string) $connection->query('SHOW CREATE TABLE timeline_event')->fetchColumn(1);
    $upgrade();
    Assert::same($tableBefore, (string) $connection->query('SHOW CREATE TABLE timeline_event')->fetchColumn(1));
    Assert::same(5, (int) $connection->query('SELECT COUNT(*) FROM timeline_event')->fetchColumn());
    Assert::same([6, 7, 8, 9], array_map(intval(...), $connection->query('SELECT nte_ID FROM note_nte ORDER BY nte_ID')->fetchAll(PDO::FETCH_COLUMN)));

    // Fresh Install.sql creates the same table definition.
    $fresh = new PDO($dsn . ';dbname=' . $freshSchema . ';charset=utf8mb4', $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $fresh);
    $normalize = static fn (string $ddl): string => preg_replace('/ AUTO_INCREMENT=\d+/', '', $ddl) ?? $ddl;
    Assert::same(
        $normalize((string) $fresh->query('SHOW CREATE TABLE timeline_event')->fetchColumn(1)),
        $normalize($tableBefore),
        'upgraded timeline_event matches Install.sql'
    );
} finally {
    $connection = null;
    $fresh = null;
    $admin->exec("DROP DATABASE `$schema`");
    $admin->exec("DROP DATABASE `$freshSchema`");
}
