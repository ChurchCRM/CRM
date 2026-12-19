<?php

declare(strict_types=1);

namespace ChurchCRM\Authorization;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\RoleQuery;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\Portal\Auth\PortalMemberUser;
use PDO;
use Propel\Runtime\Propel;
use ChurchCRM\Utils\VersionUtils;
use WeakMap;

/**
 * Staff access from role grants, module flags and resource scope.
 */
final class AuthorizationService
{
    /** @var WeakMap<User, list<string>>|null */
    private static ?WeakMap $assignedRoleKeys = null;

    private static ?bool $roleSchemaAvailable = null;
    private static ?bool $legacyColumnsPresent = null;

    public function can(User $user, string $permission): bool
    {
        $definition = PermissionRegistry::get($permission);
        if ($user instanceof PortalMemberUser || $definition === null) {
            return false;
        }

        $module = $definition->module;
        $modules = match ($module) {
            null => [],
            'sVolunteerVersion' => [$module => 'v2'], // V2 is the only installed volunteer system.
            default => [$module => SystemConfig::getBooleanValue($module)],
        };
        $staffDefault = $permission === 'directory.read' || $permission === 'events.read';
        $principal = new AccessPrincipal(
            false,
            !$staffDefault && $this->isOwner($user),
            $staffDefault ? [] : $this->roleKeysFor($user),
            [], // This compatibility seam asks only for whole-church grants.
            $modules,
        );

        return $this->decide($principal, $permission)->allowed;
    }

    public function canUseSecuritySetting(User $user, string $name): bool
    {
        $permission = match ($name) {
            'bAll' => 'directory.read',
            'bAdmin', '' => 'system.admin',
            'bAddRecords' => 'people.create',
            'bEditRecords' => 'people.update',
            'bDeleteRecords' => 'people.delete',
            'bManageGroups' => 'groups.manage',
            'bFinance' => 'finance.deposits.manage',
            'bNotes' => 'notes.read',
            'bAddEvent' => 'events.create',
            'bEmailMailto' => 'email.mailto',
            default => null,
        };

        if ($permission !== null) {
            return $this->can($user, $permission);
        }

        // Plugin menu items can name a per-user permission from userconfig_ucfg.
        return !$user instanceof PortalMemberUser
            && ($this->isOwner($user)
                || in_array('legacy-administrator', $this->roleKeysFor($user), true)
                || $this->hasUserConfigGrant($user, $name));
    }

    public function decide(AccessPrincipal $principal, string $permission): Decision
    {
        if (PermissionRegistry::get($permission) === null) {
            return Decision::deny(Decision::UNKNOWN_CAPABILITY);
        }
        if ($principal->portal) {
            return Decision::deny(Decision::STAFF_BOUNDARY);
        }
        if (!$this->moduleAllows($principal, $permission)) {
            return Decision::deny(Decision::FEATURE_OFF);
        }
        if ($permission === 'directory.read' || $permission === 'events.read'
            || $principal->owner || $this->holds($principal, $permission, Scope::ALL)
        ) {
            return Decision::allow($this->grant($permission, new Scope(Scope::ALL, 0)));
        }
        if ($this->holds($principal, $permission, Scope::MY_MINISTRIES)) {
            if ($principal->ministryIds === []) {
                return Decision::deny(Decision::SCOPE_REQUIRED);
            }

            return Decision::allow($this->grant($permission, new Scope(Scope::MY_MINISTRIES, $principal->ministryIds[0])));
        }

        return Decision::deny(Decision::NO_GRANT);
    }

    public function canReadDirectory(AccessPrincipal $principal): bool
    {
        return $this->decide($principal, 'directory.read')->allowed;
    }

    /** @return list<string> */
    private function roleKeysFor(User $user): array
    {
        if ($user->isNew()) {
            return [];
        }

        $assigned = [];
        if (self::hasRoleSchema()) {
            self::$assignedRoleKeys ??= new WeakMap();
            $assigned = self::$assignedRoleKeys[$user] ??= RoleQuery::create()
                ->filterByKind('builtin')
                ->useUserRoleQuery()
                    ->filterByUserId($user->getId())
                ->endUse()
                ->select(['Key'])
                ->find()
                ->toArray();
            // The Places role can coexist with V1 permissions before role conversion.
            if (array_diff($assigned, [BuiltinRoles::PLACES_MANAGER]) !== []) {
                return $assigned;
            }
        }

        // Upgrade scripts shipped before the role tables (the frozen 7.8.6 volunteer
        // conversion) run with this code while usr_Admin still exists. Until the
        // cutover assigns roles, answer from the V1 switches as before.
        $legacy = self::legacySwitchRoles($user);
        if ($legacy === null) {
            return $assigned;
        }

        return [...$assigned, ...$legacy];
    }

    /**
     * Roles the V1 switches give this account, or null once the cutover dropped them.
     *
     * @return list<string>|null
     */
    private static function legacySwitchRoles(User $user): ?array
    {
        $connection = Propel::getConnection();
        // The SQLite test database has no information_schema and models the post-cutover schema.
        if ($connection->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return null;
        }
        // The cutover drops usr_Admin for good, so remember an absent column for the request.
        if (self::$legacyColumnsPresent === null) {
            $columns = $connection->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_usr' AND COLUMN_NAME = 'usr_Admin'"
            )->fetchColumn();
            self::$legacyColumnsPresent = (int) $columns === 1;
        }
        if (!self::$legacyColumnsPresent) {
            return null;
        }
        $statement = $connection->prepare(
            'SELECT usr_Admin, usr_AddRecords, usr_EditRecords, usr_DeleteRecords, usr_ManageGroups,
                    usr_Finance, usr_ManageFundraisers, usr_ManageMinistries, usr_ManageMyMinistries, usr_Notes
             FROM user_usr WHERE usr_per_ID = ?'
        );
        $statement->execute([(int) $user->getId()]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        $statement->closeCursor();
        if ($row === false) {
            return [];
        }
        if ((int) $row['usr_Admin'] === 1) {
            return [BuiltinRoles::LEGACY_ADMINISTRATOR];
        }

        // Only the account's own userconfig row counts, as in V1; the shared default does not.
        $config = $connection->prepare(
            "SELECT ucfg_name FROM userconfig_ucfg
             WHERE ucfg_per_id = ? AND ucfg_permission = 'TRUE' AND ucfg_name IN ('bAddEvent', 'bEmailMailto')"
        );
        $config->execute([(int) $user->getId()]);
        $granted = $config->fetchAll(PDO::FETCH_COLUMN);

        return array_keys(array_filter([
            'people.add' => (int) $row['usr_AddRecords'] === 1,
            'people.edit' => (int) $row['usr_EditRecords'] === 1,
            'people.delete' => (int) $row['usr_DeleteRecords'] === 1,
            'groups.manage' => (int) $row['usr_ManageGroups'] === 1,
            'finance' => (int) $row['usr_Finance'] === 1,
            'fundraisers.manage' => (int) $row['usr_ManageFundraisers'] === 1,
            'ministries.manage-all' => (int) $row['usr_ManageMinistries'] === 1,
            'ministries.manage-mine' => (int) $row['usr_ManageMyMinistries'] === 1,
            'notes' => (int) $row['usr_Notes'] === 1,
            'events.add' => in_array('bAddEvent', $granted, true),
            'email' => in_array('bEmailMailto', $granted, true),
        ]));
    }

    private static function hasRoleSchema(): bool
    {
        return self::$roleSchemaAvailable ??= version_compare(VersionUtils::getDBVersion(), '7.8.8', '>=');
    }

    private function isOwner(User $user): bool
    {
        return ($user->isNew() || self::hasRoleSchema()) && (bool) $user->getIsOwner();
    }

    private function hasUserConfigGrant(User $user, string $name): bool
    {
        foreach ($user->getUserConfigs() as $config) {
            if ($config->getName() === $name) {
                return $config->getPermission() === 'TRUE';
            }
        }

        return false;
    }

    private function moduleAllows(AccessPrincipal $principal, string $permission): bool
    {
        $module = PermissionRegistry::get($permission)?->module;
        if ($module === null) {
            return true;
        }
        $value = $principal->modules[$module] ?? false;
        if ($module === 'sVolunteerVersion') {
            return $value === 'v2' || $value === 'both';
        }

        return $value === true;
    }

    private function holds(AccessPrincipal $principal, string $permission, string $scope): bool
    {
        $roles = BuiltinRoles::all();
        foreach ($principal->roleKeys as $role) {
            foreach ($roles[$role] ?? [] as $grant) {
                if ($grant['permission'] === $permission && $grant['scope'] === $scope) {
                    return true;
                }
            }
        }

        return false;
    }

    private function grant(string $permission, Scope $scope): EffectiveGrant
    {
        return new EffectiveGrant($permission, $scope, EffectiveGrant::SOURCE_GIVEN, $permission);
    }
}
