<?php

declare(strict_types=1);

namespace ChurchCRM\Authorization;

use ChurchCRM\model\ChurchCRM\RoleGrantQuery;
use ChurchCRM\model\ChurchCRM\RoleQuery;
use Propel\Runtime\Connection\ConnectionInterface;

/** Roles a church defines itself. Their grants live in the database; built-in roles' grants live in code. */
final class CustomRoles
{
    public const string KIND = 'custom';
    public const string KEY_PREFIX = 'custom-';

    /** @var array<string, array{id: int, name: string, grants: list<array{permission: string, scope: string}>}>|null */
    private static ?array $roles = null;

    /**
     * @return array<string, array{id: int, name: string, grants: list<array{permission: string, scope: string}>}>
     */
    public static function all(): array
    {
        return self::$roles ??= self::read();
    }

    /**
     * @return list<array{permission: string, scope: string}>
     */
    public static function grants(string $role): array
    {
        return str_starts_with($role, self::KEY_PREFIX) ? (self::all()[$role]['grants'] ?? []) : [];
    }

    /** Reads the roles as committed now, with locking reads. Call once the role save lock is held. */
    public static function reloadCommitted(ConnectionInterface $con): void
    {
        self::$roles = self::read($con);
    }

    public static function forget(): void
    {
        self::$roles = null;
    }

    /**
     * @return array<string, array{id: int, name: string, grants: list<array{permission: string, scope: string}>}>
     */
    private static function read(?ConnectionInterface $lockOn = null): array
    {
        $roleQuery = RoleQuery::create()->filterByKind(self::KIND)->orderByName()->select(['Id', 'Key', 'Name']);
        $rows = ($lockOn === null ? $roleQuery : $roleQuery->lockForShare())->find($lockOn);

        $roles = [];
        $keys = [];
        foreach ($rows as $row) {
            $roles[$row['Key']] = ['id' => (int) $row['Id'], 'name' => $row['Name'], 'grants' => []];
            $keys[(int) $row['Id']] = $row['Key'];
        }
        if ($keys === []) {
            return [];
        }

        $grantQuery = RoleGrantQuery::create()->filterByRoleId(array_keys($keys))->orderById()->select(['RoleId', 'Permission', 'Scope']);
        foreach (($lockOn === null ? $grantQuery : $grantQuery->lockForShare())->find($lockOn) as $grant) {
            $roles[$keys[(int) $grant['RoleId']]]['grants'][] = ['permission' => $grant['Permission'], 'scope' => $grant['Scope']];
        }

        // Earlier 7.10 snapshots stored People: Edit before it had explicit register grants.
        $registerPermissions = ['people.register.update', 'people.register.read'];
        foreach ($roles as $key => $role) {
            $grants = array_column($role['grants'], 'scope', 'permission');
            if (($grants['people.update'] ?? null) === BuiltinRoles::SCOPE_ALL
                && array_intersect($registerPermissions, array_keys($grants)) === []
            ) {
                foreach ($registerPermissions as $permission) {
                    $roles[$key]['grants'][] = ['permission' => $permission, 'scope' => BuiltinRoles::SCOPE_ALL];
                }
            }
        }

        return $roles;
    }
}
