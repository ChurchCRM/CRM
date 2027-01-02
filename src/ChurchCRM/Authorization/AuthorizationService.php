<?php

declare(strict_types=1);

namespace ChurchCRM\Authorization;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\RoleQuery;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\Portal\Auth\PortalMemberUser;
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

    public function can(User $user, string $permission, bool $allowLegacy = true): bool
    {
        $definition = PermissionRegistry::get($permission);
        if ($user instanceof PortalMemberUser || $definition === null) {
            return false;
        }

        $module = $definition->module;
        $modules = match ($module) {
            null => [],
            default => [$module => SystemConfig::getBooleanValue($module)],
        };
        $staffDefault = $permission === 'directory.read' || $permission === 'events.read';
        $principal = new AccessPrincipal(
            false,
            !$staffDefault && $this->isOwner($user),
            $staffDefault ? [] : DisabledRoles::without($this->assignedRoleKeys($user)),
            [], // This compatibility seam asks only for whole-church grants.
            $modules,
        );

        $decision = $this->decide($principal, $permission);
        if ($decision->allowed || !$allowLegacy || !$this->legacyFallbackEnabled()
            || !in_array($decision->reason, [Decision::NO_GRANT, Decision::SCOPE_REQUIRED], true)
        ) {
            return $decision->allowed;
        }

        return $this->decide(new AccessPrincipal(
            false,
            false,
            $this->legacyRoleKeysFor($user, $permission),
            [],
            $modules,
        ), $permission)->allowed;
    }

    /** True when a permission switch, not a role, is the only source of one of the user's permissions. */
    public function reliesOnLegacyPermissions(User $user): bool
    {
        if ($user instanceof PortalMemberUser || !$this->legacyFallbackEnabled()) {
            return false;
        }
        foreach (PermissionRegistry::keys() as $permission) {
            if ($this->can($user, $permission) && !$this->can($user, $permission, false)) {
                return true;
            }
        }
        if ($this->isOwner($user) || in_array('legacy-administrator', DisabledRoles::without($this->assignedRoleKeys($user)), true)) {
            return false;
        }
        foreach ($user->getUserConfigs() as $config) {
            $name = (string) $config->getName();
            if ($name !== 'bAddEvent' && $name !== 'bEmailMailto' && $config->getPermission() === 'TRUE') {
                return true;
            }
        }

        return false;
    }

    /**
     * CSV and print of the people a login can already list. Before roles every staff login had it,
     * so one still on its permission switches keeps it until it moves to roles.
     */
    public function canExportPeopleLists(User $user): bool
    {
        return $this->can($user, 'export.people') || $this->exportsPeopleListsOnlyBySwitches($user);
    }

    /** True when list export comes from permission switches, so Roles Only would take it away. */
    public function exportsPeopleListsOnlyBySwitches(User $user): bool
    {
        return !$user instanceof PortalMemberUser
            && $this->legacyFallbackEnabled()
            && !$this->can($user, 'export.people', false)
            && (($this->assignedRoleKeys($user) === [] && $this->legacySwitchRoleKeys($user) !== [])
                || $this->reliesOnLegacyPermissions($user));
    }

    /**
     * True when the login still gets access, or people-list export, from permission switches.
     * User Details, the Users list, and the Roles Only preflight all label such a login "Legacy permissions".
     */
    public function showsLegacyPermissions(User $user): bool
    {
        return $this->reliesOnLegacyPermissions($user) || $this->exportsPeopleListsOnlyBySwitches($user);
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
                || in_array('legacy-administrator', DisabledRoles::without($this->assignedRoleKeys($user)), true)
                || ($this->legacyFallbackEnabled()
                    && ($user->getAdmin() || $this->hasUserConfigGrant($user, $name))));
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

    /**
     * Every registry permission decided for an unsaved set of roles.
     *
     * @param list<string> $roleKeys
     *
     * @return array<string, Decision>
     */
    public function decideAll(bool $owner, array $roleKeys): array
    {
        $modules = [];
        foreach (PermissionRegistry::all() as $definition) {
            if ($definition->module !== null) {
                $modules[$definition->module] = SystemConfig::getBooleanValue($definition->module);
            }
        }
        $principal = new AccessPrincipal(false, $owner, array_values(array_unique($roleKeys)), [], $modules);

        $decisions = [];
        foreach (PermissionRegistry::keys() as $permission) {
            $decisions[$permission] = $this->decide($principal, $permission);
        }

        return $decisions;
    }

    /**
     * Every role the login holds, including disabled ones, which give nothing.
     *
     * @return list<string>
     */
    public function assignedRoleKeys(User $user): array
    {
        $assigned = [];
        if (!$user->isNew() && self::hasRoleSchema()) {
            self::$assignedRoleKeys ??= new WeakMap();
            $assigned = self::$assignedRoleKeys[$user] ??= RoleQuery::create()
                ->filterByKind(['builtin', CustomRoles::KIND])
                ->useUserRoleQuery()
                    ->filterByUserId($user->getId())
                ->endUse()
                ->select(['Key'])
                ->find()
                ->toArray();
        }

        return $assigned;
    }

    public function legacyFallbackEnabled(): bool
    {
        return SystemConfig::getConfigItem('sAuthorizationMode')?->getValue() !== 'roles-only';
    }

    /** @return list<string> */
    private function legacyRoleKeysFor(User $user, string $permission): array
    {
        if ($user->getAdmin()) {
            return ['legacy-administrator'];
        }

        if ($permission === 'ministries.settings.manage') {
            return [];
        }

        return $this->switchRoleKeys(
            $user,
            in_array($permission, ['events.create', 'calendars.manage'], true),
            $permission === 'email.mailto',
        );
    }

    /**
     * The built-in role each permission switch that is on for this login mirrors,
     * whether or not the permission model still honors the switches.
     *
     * @return list<string>
     */
    public function legacySwitchRoleKeys(User $user): array
    {
        return [...($user->getAdmin() ? ['legacy-administrator'] : []), ...$this->switchRoleKeys($user, true, true)];
    }

    /** @return list<string> */
    private function switchRoleKeys(User $user, bool $events, bool $email): array
    {
        return array_keys(array_filter([
            'people.add' => $user->isAddRecords(),
            'people.edit' => $user->isEditRecords(),
            'people.delete' => $user->isDeleteRecords(),
            'groups.manage' => $user->isManageGroups(),
            'finance' => $user->isFinance(),
            'fundraisers.manage' => $user->isManageFundraisers(),
            'ministries.manage-all' => $user->isManageMinistries(),
            'ministries.manage-mine' => $user->isManageMyMinistries(),
            'notes' => $user->isNotes(),
            'events.add' => $events && $this->hasUserConfigGrant($user, 'bAddEvent'),
            'email' => $email && $this->hasUserConfigGrant($user, 'bEmailMailto'),
        ]));
    }

    public static function hasRoleSchema(): bool
    {
        return self::$roleSchemaAvailable ??= version_compare(VersionUtils::getDBVersion(), '7.8.8', '>=');
    }

    public function isOwner(User $user): bool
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

        return $value === true;
    }

    /**
     * What a built-in or custom role grants. An unknown role grants nothing.
     *
     * @return list<array{permission: string, scope: string}>
     */
    public static function roleGrants(string $role): array
    {
        return BuiltinRoles::all()[$role] ?? CustomRoles::grants($role);
    }

    private function holds(AccessPrincipal $principal, string $permission, string $scope): bool
    {
        foreach ($principal->roleKeys as $role) {
            foreach (self::roleGrants($role) as $grant) {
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
