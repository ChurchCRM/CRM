<?php

declare(strict_types=1);

namespace ChurchCRM\Authorization;

use LogicException;

/**
 * One built-in role per V1 switch, plus Legacy Administrator (RBAC architecture §4).
 * `ministries.manage-mine` is the only grant whose scope is not the whole church.
 */
final class BuiltinRoles
{
    public const SCOPE_ALL = 'all';
    public const SCOPE_MY_MINISTRIES = 'my-ministries';
    public const PLACES_MANAGER = 'places-manager';
    public const LEGACY_ADMINISTRATOR = 'legacy-administrator';

    /**
     * V1 switch storage (a user_usr column or a userconfig name) to its mirror role.
     * usr_Admin is not a mirror: it becomes Legacy Administrator.
     *
     * @return array<string, string>
     */
    public static function switchRoles(): array
    {
        return [
            'usr_AddRecords' => 'people.add',
            'usr_EditRecords' => 'people.edit',
            'usr_DeleteRecords' => 'people.delete',
            'usr_ManageGroups' => 'groups.manage',
            'usr_Finance' => 'finance',
            'usr_ManageFundraisers' => 'fundraisers.manage',
            'usr_ManageMinistries' => 'ministries.manage-all',
            'usr_ManageMyMinistries' => 'ministries.manage-mine',
            'usr_Notes' => 'notes',
            'bAddEvent' => 'events.add',
            'bEmailMailto' => 'email',
        ];
    }

    public static function name(string $role): string
    {
        return match ($role) {
            'people.add' => 'People: Add',
            'people.edit' => 'People: Edit',
            'people.delete' => 'People: Delete',
            'groups.manage' => 'Groups: Manage',
            'finance' => 'Finance',
            'fundraisers.manage' => 'Fundraisers: Manage',
            'ministries.manage-all' => 'Ministries: Manage All',
            'ministries.manage-mine' => 'Ministries: Manage Mine',
            'notes' => 'Notes',
            'events.add' => 'Events: Add',
            'email' => 'Email',
            self::PLACES_MANAGER => 'Manage places',
            'administrator' => 'Administrator',
            self::LEGACY_ADMINISTRATOR => 'Legacy Administrator',
            default => throw new LogicException('Unknown built-in role: ' . $role),
        };
    }

    /**
     * @return array<string, list<array{permission: string, scope: string}>>
     */
    public static function all(): array
    {
        static $roles;

        return $roles ??= [
            'people.add' => self::grantsFor([
                'people.create',
                'families.create',
                'cart.to-family',
            ]),
            'people.edit' => self::grantsFor([
                'people.update',
                'families.update',
                'people.properties.assign',
                'whycame.update',
                'people.verify',
                'groups.member-properties.update',
            ]),
            'people.delete' => self::grantsFor([
                'people.delete',
                'families.delete',
            ]),
            'groups.manage' => self::grantsFor([
                'groups.manage',
                'groups.properties.manage',
                'sundayschool.manage',
            ]),
            'finance' => self::grantsFor([
                'finance.deposits.manage',
                'finance.pledges.manage',
                'finance.reports.read',
            ]),
            'fundraisers.manage' => self::grantsFor([
                'fundraisers.manage',
            ]),
            'ministries.manage-all' => self::grantsFor([
                'ministries.access',
                'ministries.manage',
            ]),
            'ministries.manage-mine' => [
                self::grant('ministries.access', self::SCOPE_ALL),
                self::grant('ministries.manage', self::SCOPE_MY_MINISTRIES),
            ],
            'notes' => self::grantsFor([
                'notes.read',
                'notes.create',
            ]),
            'events.add' => self::grantsFor([
                'events.create',
                'calendars.manage',
            ]),
            'email' => self::grantsFor([
                'email.mailto',
            ]),
            self::PLACES_MANAGER => self::grantsFor(['places.manage']),
            'administrator' => self::grantsFor([
                'system.admin',
                'roles.assign',
                'places.manage',
            ]),
            'legacy-administrator' => self::grantsFor(PermissionRegistry::keys()),
        ];
    }

    /**
     * @return list<array{permission: string, scope: string}>
     */
    public static function grants(string $role): array
    {
        $roles = self::all();
        if (!array_key_exists($role, $roles)) {
            throw new LogicException('Unknown built-in role: ' . $role);
        }

        return $roles[$role];
    }

    /**
     * @param list<string> $permissions
     *
     * @return list<array{permission: string, scope: string}>
     */
    private static function grantsFor(array $permissions): array
    {
        return array_map(
            static fn (string $permission): array => self::grant($permission, self::SCOPE_ALL),
            $permissions,
        );
    }

    /**
     * @return array{permission: string, scope: string}
     */
    private static function grant(string $permission, string $scope): array
    {
        if (PermissionRegistry::get($permission) === null) {
            throw new LogicException('Built-in role grants an unknown permission: ' . $permission);
        }

        return ['permission' => $permission, 'scope' => $scope];
    }
}
