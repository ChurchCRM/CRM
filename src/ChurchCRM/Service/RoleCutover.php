<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\Authorization\BuiltinRoles;
use PDO;
use Propel\Runtime\Connection\ConnectionInterface;
use Throwable;

/**
 * Converts V1 permission switches into built-in roles, then drops the columns.
 *
 * The upgrade wizard (#11717) copies one token into SESSION_ID when it starts
 * and into SESSION_BACKUP after that session's backup, and may set SESSION_OWNER
 * to the signed-in administrator. This class never chooses an owner itself.
 * MySQL commits DDL on its own, so the column drops run only after the
 * assignment transaction has committed. A mismatch rolls that transaction back
 * and leaves the switches in place.
 */
class RoleCutover
{
    public const SESSION_ID = 'rbacCutoverSession';
    public const SESSION_BACKUP = 'rbacCutoverBackup';
    public const SESSION_OWNER = 'rbacCutoverOwnerId';
    public const SCRIPT_PATH = '/mysql/upgrade/7.9.1-rbac-cutover.php';
    public const TARGET_VERSION = '7.9.1';
    public const REPORT_ACTION = 'cutover.report';
    public const COMMITTED_ACTION = 'cutover.committed';
    private const REPORT_PART_BYTES = 60000;

    /** @var list<string> */
    public const PERMISSION_COLUMNS = [
        'usr_AddRecords',
        'usr_EditRecords',
        'usr_DeleteRecords',
        'usr_ManageGroups',
        'usr_Finance',
        'usr_ManageFundraisers',
        'usr_ManageMinistries',
        'usr_ManageMyMinistries',
        'usr_Notes',
        'usr_Admin',
    ];

    /** @var list<string> */
    private const CONFIG_SWITCHES = ['bAddEvent', 'bEmailMailto'];

    public function convert(
        PDO|ConnectionInterface $db,
        ?string $sessionToken,
        ?string $backupToken,
        ?int $ownerId,
    ): void {
        $present = $this->permissionColumnsPresent($db);
        if ($present === []) {
            $this->deleteSwitchConfig($db);

            return;
        }
        if (count($present) < count(self::PERMISSION_COLUMNS) || $this->hasCommittedMarker($db)) {
            $this->dropPermissionColumns($db);
            $this->deleteSwitchConfig($db);

            return;
        }
        if ($sessionToken === null || $sessionToken === '' || $sessionToken !== $backupToken) {
            throw new RoleCutoverException(gettext('This upgrade needs a backup taken in the same session.'));
        }

        $db->beginTransaction();
        try {
            $this->seedBuiltinRoles($db);
            $users = $this->readUsers($db);
            if ($ownerId !== null && !isset($users[$ownerId])) {
                throw new RoleCutoverException(gettext('The person selected as Owner does not have a user account.'));
            }
            $config = $this->readSwitchConfig($db);
            $before = $this->readRoleKeys($db);
            $assigned = [];
            foreach ($users as $id => $user) {
                $switchesOn = $this->switchesOn($user, $config, $id);
                $roles = $this->rolesToAssign((int) $user['usr_Admin'] === 1, $switchesOn, $before[$id] ?? []);
                $this->assignRoles($db, $id, $roles);
                $assigned[$id] = $roles;
            }
            $this->verify($db, $users, $config, $before);
            if ($ownerId !== null) {
                $this->markOwner($db, $ownerId);
            }
            $this->writeReport($db, $users, $assigned, $ownerId);
            $this->writeCommittedMarker($db);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        $this->dropPermissionColumns($db);
        $this->deleteSwitchConfig($db);
    }

    /**
     * Roles written for one account. A test can add a role the columns do not grant.
     *
     * @param array<string, bool> $switchesOn
     * @param list<string> $carriedRoleKeys
     *
     * @return list<string>
     */
    protected function rolesToAssign(bool $admin, array $switchesOn, array $carriedRoleKeys): array
    {
        $roles = $carriedRoleKeys;
        if ($admin) {
            $roles[] = BuiltinRoles::LEGACY_ADMINISTRATOR;
        }
        foreach (BuiltinRoles::switchRoles() as $storage => $role) {
            if (!empty($switchesOn[$storage])) {
                $roles[] = $role;
            }
        }

        return array_values(array_unique($roles));
    }

    /**
     * @return list<string>
     */
    private function permissionColumnsPresent(PDO|ConnectionInterface $db): array
    {
        $present = [];
        $statement = $db->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        );
        foreach (self::PERMISSION_COLUMNS as $column) {
            $statement->execute(['user_usr', $column]);
            $name = $statement->fetchColumn();
            $statement->closeCursor();
            if ($this->resultHasRow($name)) {
                $present[] = $column;
            }
        }

        return $present;
    }

    public function isCommitted(PDO|ConnectionInterface $db): bool
    {
        return $this->hasCommittedMarker($db);
    }

    private function hasCommittedMarker(PDO|ConnectionInterface $db): bool
    {
        $statement = $db->prepare('SELECT 1 FROM role_audit_rau WHERE rau_Action = ? LIMIT 1');
        $statement->execute([self::COMMITTED_ACTION]);
        $marker = $statement->fetchColumn();
        $statement->closeCursor();

        return $this->resultHasRow($marker);
    }

    /**
     * Propel's statement wrapper casts PDO's false (no row) to an empty string,
     * and PDO can return the integer 1 for SELECT 1. Either value is a row.
     * The upgrade script uses the Propel connection, so an empty string is not.
     */
    private function resultHasRow(mixed $value): bool
    {
        return $value !== false && $value !== null && $value !== '';
    }

    private function seedBuiltinRoles(PDO|ConnectionInterface $db): void
    {
        $insertRole = $db->prepare(
            "INSERT IGNORE INTO role_rol (rol_Key, rol_Name, rol_Kind) VALUES (?, ?, 'builtin')",
        );
        $insertGrant = $db->prepare(
            'INSERT IGNORE INTO role_grant_rgr (rgr_rol_ID, rgr_Permission, rgr_Scope)
             SELECT rol_ID, ?, ? FROM role_rol WHERE rol_Key = ? AND rol_Kind = \'builtin\'',
        );
        foreach (BuiltinRoles::all() as $key => $grants) {
            $insertRole->execute([$key, BuiltinRoles::name($key)]);
            foreach ($grants as $grant) {
                $insertGrant->execute([$grant['permission'], $grant['scope'], $key]);
            }
        }
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function readUsers(PDO|ConnectionInterface $db): array
    {
        $columns = array_merge(['usr_per_ID', 'usr_UserName'], self::PERMISSION_COLUMNS);
        $sql = 'SELECT ' . implode(', ', $columns) . ' FROM user_usr ORDER BY usr_per_ID';
        $users = [];
        foreach ($db->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $users[(int) $row['usr_per_ID']] = $row;
        }

        return $users;
    }

    /**
     * Per-user permission rows, including the ucfg_per_id = 0 defaults.
     * Only an account's own row grants; a missing row is denied, as in V1.
     *
     * @return array<int, array<string, string>>
     */
    private function readSwitchConfig(PDO|ConnectionInterface $db): array
    {
        $statement = $db->query(
            "SELECT ucfg_per_id, ucfg_name, ucfg_permission FROM userconfig_ucfg
             WHERE ucfg_name IN ('bAddEvent', 'bEmailMailto')",
        );
        $config = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $config[(int) $row['ucfg_per_id']][(string) $row['ucfg_name']] = (string) $row['ucfg_permission'];
        }

        return $config;
    }

    /**
     * @return array<int, list<string>>
     */
    private function readRoleKeys(PDO|ConnectionInterface $db): array
    {
        $rows = $db->query(
            'SELECT uro.uro_usr_ID AS user_id, r.rol_Key AS role_key
             FROM user_role_uro uro
             JOIN role_rol r ON r.rol_ID = uro.uro_rol_ID
             ORDER BY uro.uro_usr_ID, r.rol_Key',
        )->fetchAll(PDO::FETCH_ASSOC);
        $keys = [];
        foreach ($rows as $row) {
            $keys[(int) $row['user_id']][] = (string) $row['role_key'];
        }

        return $keys;
    }

    /**
     * @param array<string, string> $user
     * @param array<int, array<string, string>> $config
     *
     * @return array<string, bool>
     */
    private function switchesOn(array $user, array $config, int $userId): array
    {
        $on = [];
        foreach (array_keys(BuiltinRoles::switchRoles()) as $storage) {
            if (str_starts_with($storage, 'usr_')) {
                $on[$storage] = (int) $user[$storage] === 1;
                continue;
            }
            // V1 read only the account's own row and denied a missing one; the shared default never applied.
            $permission = $config[$userId][$storage] ?? 'FALSE';
            $on[$storage] = $permission === 'TRUE';
        }

        return $on;
    }

    /**
     * @param list<string> $roles
     */
    private function assignRoles(PDO|ConnectionInterface $db, int $userId, array $roles): void
    {
        $statement = $db->prepare(
            'INSERT IGNORE INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedAt)
             SELECT ?, rol_ID, ? FROM role_rol WHERE rol_Key = ? AND rol_Kind = \'builtin\'',
        );
        $now = date('Y-m-d H:i:s');
        foreach ($roles as $role) {
            if (!array_key_exists($role, BuiltinRoles::all())) {
                continue;
            }
            $statement->execute([$userId, $now, $role]);
        }
    }

    /**
     * @param array<int, array<string, string>> $users
     * @param array<int, array<string, string>> $config
     * @param array<int, list<string>> $before
     */
    private function verify(PDO|ConnectionInterface $db, array $users, array $config, array $before): void
    {
        $after = $this->readRoleKeys($db);
        $switchRoles = array_values(BuiltinRoles::switchRoles());
        foreach ($users as $id => $user) {
            $admin = (int) $user['usr_Admin'] === 1;
            $switchesOn = $this->switchesOn($user, $config, $id);
            $expected = [];
            if ($admin) {
                $this->addGrants($expected, $db, BuiltinRoles::LEGACY_ADMINISTRATOR);
            }
            // An administrator's legacy role grants every permission at scope
            // all. A switch that is actually on still adds its own grants, and
            // Ministries: Manage Mine is the one whose scope is not "all".
            foreach (BuiltinRoles::switchRoles() as $storage => $role) {
                if (!empty($switchesOn[$storage])) {
                    $this->addGrants($expected, $db, $role);
                }
            }
            foreach ($before[$id] ?? [] as $carried) {
                if ($carried === BuiltinRoles::LEGACY_ADMINISTRATOR || in_array($carried, $switchRoles, true)) {
                    continue;
                }
                $this->addGrants($expected, $db, $carried);
            }

            $actual = [];
            foreach ($after[$id] ?? [] as $role) {
                $this->addGrants($actual, $db, $role);
            }
            if (array_keys($expected) !== array_keys($actual)) {
                throw new RoleCutoverException(sprintf(
                    gettext('Permission check failed for user %d. The upgrade was rolled back.'),
                    $id,
                ));
            }
        }
    }

    /**
     * @param array<string, true> $set
     */
    private function addGrants(array &$set, PDO|ConnectionInterface $db, string $role): void
    {
        foreach ($this->grantsFor($db, $role) as $grant) {
            $set[$grant['permission'] . "\0" . $grant['scope']] = true;
        }
        ksort($set);
    }

    /**
     * @return list<array{permission: string, scope: string}>
     */
    private function grantsFor(PDO|ConnectionInterface $db, string $role): array
    {
        if (array_key_exists($role, BuiltinRoles::all())) {
            return BuiltinRoles::grants($role);
        }

        $statement = $db->prepare(
            'SELECT g.rgr_Permission AS permission, g.rgr_Scope AS scope
             FROM role_grant_rgr g
             JOIN role_rol r ON r.rol_ID = g.rgr_rol_ID
             WHERE r.rol_Key = ?
             ORDER BY g.rgr_Permission, g.rgr_Scope',
        );
        $statement->execute([$role]);
        $grants = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $grants[] = ['permission' => (string) $row['permission'], 'scope' => (string) $row['scope']];
        }

        return $grants;
    }

    private function markOwner(PDO|ConnectionInterface $db, int $ownerId): void
    {
        $db->exec('UPDATE user_usr SET usr_IsOwner = 0');
        $statement = $db->prepare('UPDATE user_usr SET usr_IsOwner = 1 WHERE usr_per_ID = ?');
        $statement->execute([$ownerId]);
    }

    /**
     * @param array<int, array<string, string>> $users
     * @param array<int, list<string>> $assigned
     */
    private function writeReport(PDO|ConnectionInterface $db, array $users, array $assigned, ?int $ownerId): void
    {
        $names = $this->personNames($db, array_keys($users));
        $listed = [];
        foreach ($users as $id => $user) {
            $roles = $assigned[$id] ?? [];
            sort($roles);
            $listed[] = [
                'id' => $id,
                'name' => $names[$id] ?? (string) $user['usr_UserName'],
                'roles' => $roles,
            ];
        }
        $header = [
            'ownerId' => $ownerId,
            'ownerName' => $ownerId === null ? null : ($names[$ownerId] ?? (string) ($users[$ownerId]['usr_UserName'] ?? '')),
            'transfer' => gettext('The Owner opens their user account, chooses Transfer ownership, picks an active account, and signs in again. The Owner cannot be deleted or demoted.'),
        ];
        // rau_Detail is TEXT (65,535 bytes), so split the account list into parts that fit.
        $parts = [];
        $current = [];
        foreach ($listed as $entry) {
            $candidate = [...$current, $entry];
            if ($current !== [] && strlen(json_encode(['users' => $candidate], JSON_THROW_ON_ERROR)) > self::REPORT_PART_BYTES) {
                $parts[] = $current;
                $current = [$entry];
            } else {
                $current = $candidate;
            }
        }
        $parts[] = $current;
        $details = [];
        foreach ($parts as $index => $part) {
            $details[] = json_encode($header + [
                'part' => $index + 1,
                'parts' => count($parts),
                'users' => $part,
            ], JSON_THROW_ON_ERROR);
        }

        $insert = $db->prepare(
            'INSERT INTO role_audit_rau (rau_Actor_usr_ID, rau_Subject_usr_ID, rau_Action, rau_Detail, rau_Time)
             VALUES (?, ?, ?, ?, ?)',
        );
        $now = date('Y-m-d H:i:s');
        $admins = [];
        foreach ($users as $id => $user) {
            if ((int) $user['usr_Admin'] === 1) {
                $admins[] = $id;
            }
        }
        if ($admins === []) {
            $admins = [null];
        }
        foreach ($admins as $adminId) {
            foreach ($details as $detail) {
                $insert->execute([$ownerId, $adminId, self::REPORT_ACTION, $detail, $now]);
            }
        }
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, string>
     */
    private function personNames(PDO|ConnectionInterface $db, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $exists = $db->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
        );
        $exists->execute(['person_per']);
        if ((int) $exists->fetchColumn() === 0) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $statement = $db->prepare(
            "SELECT per_ID, per_FirstName, per_LastName FROM person_per WHERE per_ID IN ($placeholders)",
        );
        $statement->execute($ids);
        $names = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $name = trim((string) $row['per_FirstName'] . ' ' . (string) $row['per_LastName']);
            if ($name !== '') {
                $names[(int) $row['per_ID']] = $name;
            }
        }

        return $names;
    }

    private function writeCommittedMarker(PDO|ConnectionInterface $db): void
    {
        $statement = $db->prepare(
            'INSERT INTO role_audit_rau (rau_Actor_usr_ID, rau_Subject_usr_ID, rau_Action, rau_Detail, rau_Time)
             VALUES (NULL, NULL, ?, ?, ?)',
        );
        $statement->execute([self::COMMITTED_ACTION, '{}', date('Y-m-d H:i:s')]);
    }

    private function dropPermissionColumns(PDO|ConnectionInterface $db): void
    {
        $exists = $db->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        );
        foreach (self::PERMISSION_COLUMNS as $column) {
            $exists->execute(['user_usr', $column]);
            if ((int) $exists->fetchColumn() === 0) {
                continue;
            }
            $db->exec('ALTER TABLE `user_usr` DROP COLUMN `' . $column . '`');
        }
    }

    private function deleteSwitchConfig(PDO|ConnectionInterface $db): void
    {
        $db->exec(
            "DELETE FROM userconfig_ucfg WHERE ucfg_name IN ('bAddEvent', 'bEmailMailto')",
        );
    }
}
