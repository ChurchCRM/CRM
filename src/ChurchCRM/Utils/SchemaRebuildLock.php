<?php

namespace ChurchCRM\Utils;

use Propel\Runtime\Propel;

/**
 * Marks a database whose schema is being installed, upgraded, restored or cleared.
 *
 * A MySQL named lock, because it needs no table to exist and the server frees it
 * if the request doing the rebuild dies. A rebuild also holds the backup lock, so a
 * backup and a rebuild never overlap, while page loads wait only for a rebuild.
 */
class SchemaRebuildLock
{
    private const string NAME_PREFIX = 'churchcrm-rebuild-';
    private const string BACKUP_PREFIX = 'churchcrm-backup-';

    public static function isHeld(): bool
    {
        return (int) self::select('IS_USED_LOCK(?) IS NOT NULL') === 1;
    }

    public static function acquire(): bool
    {
        // A reload or a closed tab must not leave the schema half built.
        ignore_user_abort(true);

        if ((int) self::select('GET_LOCK(?, 0)') !== 1) {
            return false;
        }
        if ((int) self::select('GET_LOCK(?, 0)', self::backupName()) !== 1) {
            self::select('RELEASE_LOCK(?)');

            return false;
        }

        return true;
    }

    public static function release(): void
    {
        self::select('RELEASE_LOCK(?)', self::backupName());
        self::select('RELEASE_LOCK(?)');
    }

    /**
     * Run a backup: never during a rebuild or another backup, and without holding page loads back.
     *
     * @throws \RuntimeException code 409 when another request is rebuilding or backing up
     */
    public static function runBackup(callable $work): mixed
    {
        if ((int) self::select('GET_LOCK(?, 0)', self::backupName()) !== 1) {
            throw new \RuntimeException(gettext('Another database rebuild is already running. Try again shortly.'), 409);
        }
        try {
            if ((int) self::select('COALESCE(IS_USED_LOCK(?) <> CONNECTION_ID(), 0)') === 1) {
                throw new \RuntimeException(gettext('Another database rebuild is already running. Try again shortly.'), 409);
            }

            return $work();
        } finally {
            self::select('RELEASE_LOCK(?)', self::backupName());
        }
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

    private static function backupName(): string
    {
        return self::BACKUP_PREFIX . substr(sha1(self::databaseName()), 0, 40);
    }

    private static function databaseName(): string
    {
        // Asked of the connection: Propel can be configured without Bootstrapper::init().
        return (string) Propel::getConnection()->query('SELECT DATABASE()')->fetchColumn();
    }

    private static function select(string $expression, ?string $name = null): mixed
    {
        $statement = Propel::getConnection()->prepare('SELECT ' . $expression);
        $statement->execute([$name ?? self::name()]);

        return $statement->fetchColumn();
    }
}
