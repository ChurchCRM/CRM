<?php

namespace ChurchCRM\Utils;

use Propel\Runtime\Propel;

/**
 * Marks a database whose schema is being installed, upgraded, restored or cleared.
 *
 * A MySQL named lock, because it needs no table to exist and the server frees it
 * if the request doing the rebuild dies.
 */
class SchemaRebuildLock
{
    private const NAME_SQL = "CONCAT('churchcrm-rebuild-', SHA1(DATABASE()))";

    public static function isHeld(): bool
    {
        return (int) self::select('IS_USED_LOCK(' . self::NAME_SQL . ') IS NOT NULL') === 1;
    }

    public static function acquire(): bool
    {
        // A reload or a closed tab must not leave the schema half built.
        ignore_user_abort(true);

        return (int) self::select('GET_LOCK(' . self::NAME_SQL . ', 0)') === 1;
    }

    public static function release(): void
    {
        self::select('RELEASE_LOCK(' . self::NAME_SQL . ')');
    }

    /**
     * @throws \RuntimeException code 409 when another request is rebuilding
     */
    public static function run(callable $work): mixed
    {
        if (!self::acquire()) {
            throw new \RuntimeException(gettext('Another database rebuild is already running. Try again shortly.'), 409);
        }
        try {
            return $work();
        } finally {
            self::release();
        }
    }

    private static function select(string $expression): mixed
    {
        return Propel::getConnection()->query('SELECT ' . $expression)->fetchColumn();
    }
}
