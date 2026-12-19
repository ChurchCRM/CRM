<?php

declare(strict_types=1);

use ChurchCRM\Service\RoleCutover;
use ChurchCRM\Service\RoleCutoverException;
use ChurchCRM\Utils\SQLUtils;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

/**
 * Adds administrator to every account so a non-admin's grants no longer match the switches.
 */
final class MismatchedRoleCutover extends RoleCutover
{
    protected function rolesToAssign(bool $admin, array $switchesOn, array $carriedRoleKeys): array
    {
        $roles = parent::rolesToAssign($admin, $switchesOn, $carriedRoleKeys);
        $roles[] = 'administrator';

        return $roles;
    }
}

$admin = new PDO(getenv('UPGRADE_TEST_DSN'), getenv('UPGRADE_TEST_USER'), getenv('UPGRADE_TEST_PASSWORD'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$schemas = [];

$open = static function () use ($admin, &$schemas): PDO {
    $schema = 'role_cutover_' . bin2hex(random_bytes(6));
    $schemas[] = $schema;
    $admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $db = new PDO(getenv('UPGRADE_TEST_DSN') . ';dbname=' . $schema . ';charset=utf8mb4', getenv('UPGRADE_TEST_USER'), getenv('UPGRADE_TEST_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $db->exec(
        'CREATE TABLE user_usr (
            usr_per_ID mediumint(9) unsigned NOT NULL,
            usr_UserName varchar(50) NOT NULL,
            usr_IsOwner tinyint(1) unsigned NOT NULL DEFAULT 0,
            usr_AddRecords tinyint(1) unsigned NOT NULL DEFAULT 0,
            usr_EditRecords tinyint(1) unsigned NOT NULL DEFAULT 0,
            usr_DeleteRecords tinyint(1) unsigned NOT NULL DEFAULT 0,
            usr_ManageGroups tinyint(1) unsigned NOT NULL DEFAULT 0,
            usr_Finance tinyint(1) unsigned NOT NULL DEFAULT 0,
            usr_ManageFundraisers tinyint(1) unsigned NOT NULL DEFAULT 0,
            usr_ManageMinistries tinyint(1) unsigned NOT NULL DEFAULT 0,
            usr_ManageMyMinistries tinyint(1) unsigned NOT NULL DEFAULT 0,
            usr_Notes tinyint(1) unsigned NOT NULL DEFAULT 0,
            usr_Admin tinyint(1) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (usr_per_ID)
        ) ENGINE=InnoDB',
    );
    $db->exec(
        'CREATE TABLE userconfig_ucfg (
            ucfg_per_id int NOT NULL,
            ucfg_id int NOT NULL,
            ucfg_name varchar(50) NOT NULL,
            ucfg_permission enum(\'FALSE\',\'TRUE\') NOT NULL DEFAULT \'FALSE\',
            PRIMARY KEY (ucfg_per_id, ucfg_id)
        ) ENGINE=InnoDB',
    );
    $db->exec(
        'CREATE TABLE person_per (
            per_ID int NOT NULL,
            per_FirstName varchar(50) NOT NULL,
            per_LastName varchar(50) NOT NULL,
            PRIMARY KEY (per_ID)
        ) ENGINE=InnoDB',
    );
    SQLUtils::sqlImport(APP_ROOT . '/mysql/upgrade/7.8.8-role-tables.sql', $db);

    return $db;
};

$seed = static function (PDO $db): void {
    $db->exec(
        "INSERT INTO person_per (per_ID, per_FirstName, per_LastName) VALUES
            (1, 'Ada', 'Admin'), (2, 'Bea', 'Editor'), (3, 'Cam', 'Events'), (4, 'Dee', 'None')",
    );
    $db->exec(
        "INSERT INTO user_usr (usr_per_ID, usr_UserName, usr_Admin, usr_Finance, usr_AddRecords, usr_ManageMyMinistries) VALUES
            (1, 'ada', 1, 1, 0, 1),
            (2, 'bea', 0, 0, 1, 0),
            (3, 'cam', 0, 0, 0, 0),
            (4, 'dee', 0, 0, 0, 0)",
    );
    $db->exec(
        "INSERT INTO userconfig_ucfg (ucfg_per_id, ucfg_id, ucfg_name, ucfg_permission) VALUES
            (0, 0, 'bEmailMailto', 'TRUE'),
            (0, 10, 'bAddEvent', 'FALSE'),
            (2, 10, 'bAddEvent', 'FALSE'),
            (3, 0, 'bEmailMailto', 'FALSE'),
            (3, 10, 'bAddEvent', 'TRUE'),
            (4, 0, 'bEmailMailto', 'FALSE'),
            (4, 10, 'bAddEvent', 'FALSE')",
    );
    $db->exec("INSERT INTO role_rol (rol_Key, rol_Name, rol_Kind) VALUES ('places-manager', 'Manage places', 'builtin')");
    $db->exec(
        "INSERT INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedAt)
         SELECT 2, rol_ID, '2020-01-01 00:00:00' FROM role_rol WHERE rol_Key = 'places-manager'",
    );
};

$rolesOf = static function (PDO $db, int $id): array {
    $statement = $db->prepare(
        'SELECT r.rol_Key FROM user_role_uro uro
         JOIN role_rol r ON r.rol_ID = uro.uro_rol_ID
         WHERE uro.uro_usr_ID = ? ORDER BY r.rol_Key',
    );
    $statement->execute([$id]);

    return $statement->fetchAll(PDO::FETCH_COLUMN);
};

$columnCount = static function (PDO $db): int {
    return (int) $db->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_usr'
           AND COLUMN_NAME IN ('usr_Admin','usr_AddRecords','usr_EditRecords','usr_DeleteRecords','usr_ManageGroups','usr_Finance','usr_ManageFundraisers','usr_ManageMinistries','usr_ManageMyMinistries','usr_Notes')",
    )->fetchColumn();
};

try {
    $refused = $open();
    $seed($refused);
    Assert::exception(
        static fn () => (new RoleCutover())->convert($refused, null, null, 1),
        RoleCutoverException::class,
    );
    Assert::same(10, $columnCount($refused), 'A missing backup leaves the switches');
    Assert::same(0, (int) $refused->query("SELECT COUNT(*) FROM role_rol WHERE rol_Key = 'legacy-administrator'")->fetchColumn());
    Assert::same(['places-manager'], $rolesOf($refused, 2));

    $unknown = $open();
    $seed($unknown);
    Assert::exception(
        static fn () => (new RoleCutover())->convert($unknown, 'session-token', 'session-token', 999),
        RoleCutoverException::class,
    );
    Assert::same(10, $columnCount($unknown));
    Assert::same(0, (int) $unknown->query('SELECT COUNT(*) FROM role_audit_rau')->fetchColumn());

    $mismatch = $open();
    $seed($mismatch);
    Assert::exception(
        static fn () => (new MismatchedRoleCutover())->convert($mismatch, 'session-token', 'session-token', 1),
        RoleCutoverException::class,
    );
    Assert::same(10, $columnCount($mismatch), 'A failed check rolls the conversion back');
    Assert::same(['places-manager'], $rolesOf($mismatch, 2), 'The carried places role survives the rollback');
    Assert::same(0, (int) $mismatch->query('SELECT usr_IsOwner FROM user_usr WHERE usr_per_ID = 1')->fetchColumn());

    $kept = $open();
    $seed($kept);
    $kept->exec('UPDATE user_usr SET usr_IsOwner = 1 WHERE usr_per_ID = 4');
    (new RoleCutover())->convert($kept, 'session-token', 'session-token', null);
    Assert::same(0, $columnCount($kept));
    Assert::same(1, (int) $kept->query('SELECT usr_IsOwner FROM user_usr WHERE usr_per_ID = 4')->fetchColumn(), 'No owner id leaves the existing flag');
    Assert::same(0, (int) $kept->query('SELECT COUNT(*) FROM user_usr WHERE usr_per_ID <> 4 AND usr_IsOwner = 1')->fetchColumn());

    $db = $open();
    $seed($db);
    (new RoleCutover())->convert($db, 'session-token', 'session-token', 1);
    Assert::same(0, $columnCount($db));
    Assert::same(0, (int) $db->query("SELECT COUNT(*) FROM userconfig_ucfg WHERE ucfg_name IN ('bAddEvent','bEmailMailto')")->fetchColumn());
    // User 1 is an administrator with no bEmailMailto row of their own; Legacy Administrator already grants Email.
    Assert::same(['finance', 'legacy-administrator', 'ministries.manage-mine'], $rolesOf($db, 1));
    // User 2 has no bEmailMailto row of its own, so the shared TRUE default does not grant Email, as in V1.
    Assert::same(['people.add', 'places-manager'], $rolesOf($db, 2));
    Assert::same(['events.add'], $rolesOf($db, 3));
    Assert::same([], $rolesOf($db, 4));
    Assert::same(1, (int) $db->query('SELECT COUNT(*) FROM user_role_uro uro JOIN role_rol r ON r.rol_ID = uro.uro_rol_ID WHERE uro.uro_usr_ID = 2 AND r.rol_Key = \'places-manager\'')->fetchColumn());
    Assert::same(1, (int) $db->query('SELECT usr_IsOwner FROM user_usr WHERE usr_per_ID = 1')->fetchColumn());
    Assert::same(0, (int) $db->query('SELECT COUNT(*) FROM user_usr WHERE usr_per_ID <> 1 AND usr_IsOwner = 1')->fetchColumn());

    $report = $db->query("SELECT rau_Subject_usr_ID, rau_Detail FROM role_audit_rau WHERE rau_Action = 'cutover.report'")->fetchAll(PDO::FETCH_ASSOC);
    Assert::count(1, $report);
    Assert::same('1', (string) $report[0]['rau_Subject_usr_ID']);
    $detail = json_decode((string) $report[0]['rau_Detail'], true, 512, JSON_THROW_ON_ERROR);
    Assert::same(1, $detail['ownerId']);
    Assert::same('Ada Admin', $detail['ownerName']);
    Assert::contains('Transfer ownership', $detail['transfer']);
    Assert::same(['finance', 'legacy-administrator', 'ministries.manage-mine'], $detail['users'][0]['roles']);
    Assert::same('Bea Editor', $detail['users'][1]['name']);

    $beforeSecond = $rolesOf($db, 1);
    (new RoleCutover())->convert($db, null, null, null);
    Assert::same($beforeSecond, $rolesOf($db, 1), 'A finished cutover can run again without a backup');

    foreach (RoleCutover::PERMISSION_COLUMNS as $column) {
        $db->exec("ALTER TABLE user_usr ADD COLUMN `$column` tinyint(1) unsigned NOT NULL DEFAULT 0");
    }
    (new RoleCutover())->convert($db, null, null, null);
    Assert::same(0, $columnCount($db), 'A committed cutover only finishes the drops');
    Assert::same($beforeSecond, $rolesOf($db, 1));

    $db->exec('ALTER TABLE user_usr ADD COLUMN usr_Notes tinyint(1) unsigned NOT NULL DEFAULT 0');
    (new RoleCutover())->convert($db, null, null, null);
    Assert::same(0, $columnCount($db));

    $nobody = $open();
    $nobody->exec("INSERT INTO user_usr (usr_per_ID, usr_UserName) VALUES (8, 'member')");
    $nobody->exec("INSERT INTO userconfig_ucfg (ucfg_per_id, ucfg_id, ucfg_name, ucfg_permission) VALUES (0, 0, 'bEmailMailto', 'FALSE'), (0, 10, 'bAddEvent', 'FALSE')");
    (new RoleCutover())->convert($nobody, 'session-token', 'session-token', null);
    $subject = $nobody->query("SELECT rau_Subject_usr_ID FROM role_audit_rau WHERE rau_Action = 'cutover.report'")->fetchColumn();
    Assert::null($subject, 'With no administrator the report is still stored');
} finally {
    foreach ($schemas as $schema) {
        $admin->exec("DROP DATABASE IF EXISTS `$schema`");
    }
}
