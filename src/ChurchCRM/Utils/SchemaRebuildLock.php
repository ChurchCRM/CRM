<?php

namespace ChurchCRM\Utils;

use ChurchCRM\Bootstrapper;
use Propel\Runtime\Propel;

/**
 * Marks a database whose schema is being installed, upgraded, restored or cleared.
 *
 * A MySQL named lock, because it needs no table to exist and the server frees it
 * if the request doing the rebuild dies.
 */
class SchemaRebuildLock
{
    private const NAME_PREFIX = 'churchcrm-rebuild-';

    public static function isHeld(): bool
    {
        return (int) self::select('IS_USED_LOCK(?) IS NOT NULL') === 1;
    }

    public static function acquire(): bool
    {
        // A reload or a closed tab must not leave the schema half built.
        ignore_user_abort(true);

        return (int) self::select('GET_LOCK(?, 0)') === 1;
    }

    public static function release(): void
    {
        self::select('RELEASE_LOCK(?)');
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

    /**
     * Named-lock name for this database. Hashed in PHP so it does not depend on
     * SHA1() or SHA2() existing in MySQL. GET_LOCK names are at most 64 characters.
     */
    private static function name(): string
    {
        return self::NAME_PREFIX . substr(sha1(self::databaseName()), 0, 40);
    }

    private static function databaseName(): string
    {
        if (preg_match('/(?:^|;)dbname=([^;]+)/', Bootstrapper::getDSN(), $matches) === 1 && $matches[1] !== '') {
            return $matches[1];
        }

        throw new \RuntimeException('Schema rebuild lock: the database name is missing from the connection DSN.');
    }

    private static function select(string $expression): mixed
    {
        $statement = Propel::getConnection()->prepare('SELECT ' . $expression);
        $statement->execute([self::name()]);

        return $statement->fetchColumn();
    }
}
