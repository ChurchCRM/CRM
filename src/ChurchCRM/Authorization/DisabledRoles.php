<?php

declare(strict_types=1);

namespace ChurchCRM\Authorization;

use ChurchCRM\model\ChurchCRM\RoleQuery;
use ChurchCRM\Utils\VersionUtils;
use Propel\Runtime\Connection\ConnectionInterface;

/** Roles the church turned off. Someone may still hold one, and it gives them nothing. */
final class DisabledRoles
{
    /** @var list<string>|null */
    private static ?array $keys = null;

    /** @return list<string> */
    public static function keys(): array
    {
        // The administrator who runs the upgrade signs in before the column exists.
        return self::$keys ??= version_compare(VersionUtils::getDBVersion(), '7.10.0', '>=') ? self::read() : [];
    }

    /**
     * The held roles that count.
     *
     * @param list<string> $roleKeys
     *
     * @return list<string>
     */
    public static function without(array $roleKeys): array
    {
        return $roleKeys === [] ? [] : array_values(array_diff($roleKeys, self::keys()));
    }

    /** Reads the roles as committed now, with locking reads. Call once the role save lock is held. */
    public static function reloadCommitted(ConnectionInterface $con): void
    {
        self::$keys = self::read($con);
    }

    public static function forget(): void
    {
        self::$keys = null;
    }

    /** @return list<string> */
    private static function read(?ConnectionInterface $lockOn = null): array
    {
        $query = RoleQuery::create()->filterByDisabled(true)->select(['Key']);

        return ($lockOn === null ? $query : $query->lockForShare())->find($lockOn)->toArray();
    }
}
