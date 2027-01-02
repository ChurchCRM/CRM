<?php

declare(strict_types=1);

namespace ChurchCRM\Authorization;

use LogicException;

/**
 * The five roles a church can give (UserRoleService::CHURCH_ROLES), and the pieces custom roles are
 * built from. A piece also stands in for the V1 switch it mirrors (RBAC architecture §4).
 * `ministries.manage-mine` is the only grant whose scope is not the whole church.
 */
final class BuiltinRoles
{
    public const string SCOPE_ALL = 'all';
    public const string SCOPE_MY_MINISTRIES = 'my-ministries';
    public const string PLACES_MANAGER = 'places-manager';

    /** Running the church's system does not mean seeing its money or its pastoral notes. */
    public const array NOT_FOR_ADMINISTRATOR = [
        'finance.deposits.manage',
        'finance.pledges.manage',
        'finance.reports.read',
        'fundraisers.manage',
        'notes.read',
        'notes.create',
        'notes.private.read',
    ];

    /**
     * @return array<string, list<array{permission: string, scope: string}>>
     */
    public static function all(): array
    {
        static $roles;

        $office = [
            'people.create',
            'families.create',
            'cart.to-family',
            'people.update',
            'families.update',
            'people.properties.assign',
            'whycame.update',
            'people.verify',
            'groups.member-properties.update',
            'groups.manage',
            'groups.properties.manage',
            'sundayschool.manage',
            'events.create',
            'calendars.manage',
            'places.manage',
            'email.mailto',
            'export.people',
            'groups.roles.manage',
            'groups.settings.manage',
            'people.register.update',
            'people.register.read',
        ];

        return $roles ??= [
            'office-staff' => self::grantsFor($office),
            'pastor' => self::grantsFor([...$office, 'notes.read', 'notes.create']),
            'finance-manager' => self::grantsFor([
                'finance.deposits.manage',
                'finance.pledges.manage',
                'finance.reports.read',
                'finance.settings.manage',
                'fundraisers.manage',
            ]),
            'notes.view' => self::grantsFor([
                'notes.read',
            ]),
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
                'people.register.update',
                'people.register.read',
            ]),
            'people.delete' => self::grantsFor([
                'people.delete',
                'families.delete',
            ]),
            'people.export' => self::grantsFor([
                'export.people',
            ]),
            'email.log' => self::grantsFor([
                'communication.log.read',
            ]),
            'email.settings' => self::grantsFor([
                'email.settings.manage',
            ]),
            'groups.manage' => self::grantsFor([
                'groups.manage',
                'groups.properties.manage',
                'sundayschool.manage',
            ]),
            'groups.roles' => self::grantsFor([
                'groups.roles.manage',
            ]),
            'groups.settings' => self::grantsFor([
                'groups.settings.manage',
            ]),
            'sunday-school-teacher' => self::grantsFor([
                'sundayschool.manage',
                'sundayschool.events.manage',
            ]),
            'finance' => self::grantsFor([
                'finance.deposits.manage',
                'finance.pledges.manage',
                'finance.reports.read',
            ]),
            'finance.settings' => self::grantsFor([
                'finance.deposits.manage',
                'finance.pledges.manage',
                'finance.reports.read',
                'finance.settings.manage',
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
                self::grant('ministries.settings.manage', self::SCOPE_ALL),
            ],
            'ministries.settings' => self::grantsFor(['ministries.settings.manage']),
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
            'administrator' => self::grantsFor(array_values(array_diff(PermissionRegistry::keys(), self::NOT_FOR_ADMINISTRATOR))),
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

    /** The scoped Ministry Coordinator area and the church-wide settings area are separate choices. */
    public static function areaGrants(string $area): array
    {
        $grants = self::grants($area);

        return $area === 'ministries.manage-mine'
            ? array_values(array_filter($grants, static fn (array $grant): bool => $grant['permission'] !== 'ministries.settings.manage'))
            : $grants;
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
