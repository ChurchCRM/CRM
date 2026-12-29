<?php

namespace ChurchCRM\Utils;

use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

/**
 * A transaction the database ended because another transaction changed the same rows: a deadlock,
 * or, on MariaDB with innodb_snapshot_isolation (on by default from 11.6.2), a locking read of a row
 * changed after this transaction's first plain read. MariaDB 10.x and MySQL return the latest row
 * instead. Either way the server has rolled the whole transaction back, so only running it again
 * from the start can succeed.
 */
final class TransactionConflict
{
    /** ER_CHECKREAD ("Record has changed since last read") and ER_LOCK_DEADLOCK. */
    private const array ERROR_CODES = [1020, 1213];

    public static function is(\Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof \PDOException && in_array((int) ($cause->errorInfo[1] ?? 0), self::ERROR_CODES, true)) {
                return true;
            }
        }

        return false;
    }

    public static function message(): string
    {
        return gettext('Someone else changed these records at the same time, so nothing was saved. Try again.');
    }

    /**
     * Runs the work in a transaction, and again from the start when it ends in a conflict. Inside a
     * caller's transaction it runs once: the caller's own work was rolled back too, so the conflict
     * goes to the caller. The work must leave effects outside the database (hooks, email, files) until
     * it has returned. Instance pooling is off meanwhile, because an attempt must not reuse a row that
     * a rolled-back attempt read or changed.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    public static function retry(ConnectionInterface $con, \Closure $work, int $attempts = 2): mixed
    {
        if ($con->inTransaction()) {
            return $con->transaction($work);
        }
        $turnedOff = Propel::disableInstancePooling();
        try {
            for ($attempt = 1; ; $attempt++) {
                try {
                    return $con->transaction($work);
                } catch (\Throwable $e) {
                    if ($attempt >= $attempts || !self::is($e)) {
                        throw $e;
                    }
                    usleep(random_int(10, 50) * 1000 * $attempt);
                }
            }
        } finally {
            if ($turnedOff) {
                Propel::enableInstancePooling();
            }
        }
    }
}
