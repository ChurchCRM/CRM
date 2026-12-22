<?php

namespace ChurchCRM\Backup;

use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\SchemaRebuildLock;
use Propel\Runtime\Propel;

/**
 * Keeps the live schema while a restore imports a backup into the same database.
 *
 * Every table and view moves to a crmrb_ name in one atomic RENAME TABLE, so the backup
 * imports into free names. Foreign keys, CHECK constraints and triggers keep names that are
 * unique across the database, so they are recorded and dropped first, and added back if the
 * restore fails. The record is the crmrb__state table in the same database: a request that
 * dies part way leaves enough behind for the next page load to put the live schema back.
 *
 * While crmrb__state exists the restore is undecided. Dropping it is the commit.
 * Every method runs while the caller holds SchemaRebuildLock.
 */
final class LiveSchemaSetAside
{
    public const string PREFIX = 'crmrb_';
    private const string STATE = 'crmrb__state';
    private const string PROBE = 'crmrb__probe';

    private string $database;

    private bool $isMariaDb;

    /**
     * @param \PDO|\Propel\Runtime\Connection\ConnectionInterface $connection
     */
    private function __construct(private $connection)
    {
        $this->database = (string) $connection->query('SELECT DATABASE()')->fetchColumn();
        $this->isMariaDb = str_contains((string) $connection->query('SELECT VERSION()')->fetchColumn(), 'MariaDB');
    }

    /**
     * Move every live table and view aside.
     *
     * @throws RestorePrivilegeException when the database user cannot move tables; nothing changed
     * @throws RestoreRolledBackException when moving failed part way and the live schema was put back
     */
    public static function begin($connection): self
    {
        $setAside = new self($connection);
        $setAside->finishAbandoned();
        $setAside->probePrivileges();

        try {
            $objects = $setAside->liveObjects();
            $setAside->record($objects);
            $setAside->dropDatabaseWideNames();
            if ($objects !== []) {
                $connection->exec('RENAME TABLE ' . implode(', ', array_map(
                    static fn (string $name): string => self::quote($name) . ' TO ' . self::quote(self::PREFIX . $name),
                    array_keys($objects),
                )));
            }
        } catch (\Throwable $e) {
            $setAside->putBack();

            throw new RestoreRolledBackException('Could not set the live schema aside: ' . $e->getMessage(), 0, $e);
        }
        LoggerUtils::getAppLogger()->info('Live schema set aside for the restore', ['objects' => count($objects)]);

        return $setAside;
    }

    /**
     * Put back a set-aside schema whose restore stopped without deciding. Skipped while
     * another request holds the rebuild lock: that request is still restoring.
     */
    public static function recoverAbandoned(): void
    {
        if (!SchemaRebuildLock::acquire()) {
            return;
        }
        try {
            (new self(Propel::getConnection()))->finishAbandoned();
        } finally {
            SchemaRebuildLock::release();
        }
    }

    /**
     * @param string[] $tableNames
     */
    public static function anySetAside(array $tableNames): bool
    {
        foreach ($tableNames as $name) {
            if (str_starts_with((string) $name, self::PREFIX)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The restored database must let staff sign in before the live schema is discarded.
     */
    public function confirmRestored(): void
    {
        $this->resetConnection('COMMIT');
        $users = (int) $this->connection->query('SELECT COUNT(*) FROM `user_usr`')->fetchColumn();
        $this->connection->query('SELECT COUNT(*) FROM `config_cfg`')->fetchColumn();
        if ($users < 1) {
            throw new \RuntimeException('The restored database has no user accounts');
        }
    }

    /**
     * Keep the restored database: drop the state (the commit), then the set-aside schema.
     */
    public function discard(): void
    {
        $this->connection->exec('DROP TABLE ' . self::quote(self::STATE));
        try {
            $this->dropSetAside();
        } catch (\Throwable $e) {
            // The restore is kept; the next page load drops what is left.
            LoggerUtils::getAppLogger()->warning('Could not drop the set-aside schema yet: ' . $e->getMessage());
        }
        LoggerUtils::getAppLogger()->info('Restored database kept; set-aside schema dropped');
    }

    /**
     * Drop whatever the import created and move the set-aside schema back, with its
     * foreign keys, CHECK constraints and triggers. Safe to run again after it stops part way.
     */
    public function putBack(): void
    {
        $this->resetConnection('ROLLBACK');
        if (!$this->exists(self::STATE)) {
            return;
        }
        $rows = $this->connection->query('SELECT `kind`, `tbl`, `name`, `definition`, `sql_mode` FROM ' . self::quote(self::STATE) . ' ORDER BY `id`')->fetchAll(\PDO::FETCH_ASSOC);
        $objects = array_values(array_filter($rows, static fn (array $row): bool => in_array($row['kind'], ['table', 'view'], true)));

        $this->connection->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            if ($objects === [] || $this->exists(self::PREFIX . $objects[0]['name'])) {
                foreach ($this->namesOf('VIEW', false) as $view) {
                    $this->connection->exec('DROP VIEW ' . self::quote($view));
                }
                foreach ($this->namesOf('BASE TABLE', false) as $table) {
                    $this->connection->exec('DROP TABLE ' . self::quote($table));
                }
                if ($objects !== []) {
                    $this->connection->exec('RENAME TABLE ' . implode(', ', array_map(
                        static fn (array $row): string => self::quote(self::PREFIX . $row['name']) . ' TO ' . self::quote($row['name']),
                        $objects,
                    )));
                }
            }
            $this->addBackDatabaseWideNames($rows);
            $this->connection->exec('DROP TABLE ' . self::quote(self::STATE));
        } finally {
            $this->connection->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
        LoggerUtils::getAppLogger()->warning('Restore did not complete; the previous database was put back');
    }

    private function finishAbandoned(): void
    {
        if ($this->exists(self::STATE)) {
            LoggerUtils::getAppLogger()->warning('Found a restore that stopped part way; putting the previous database back');
            $this->putBack();
        } else {
            $this->dropSetAside();
        }
    }

    /**
     * Do on a scratch table what a restore does to every table, before anything live changes.
     */
    private function probePrivileges(): void
    {
        $probe = self::quote(self::PROBE);
        $moved = self::quote(self::PROBE . '_moved');
        try {
            // The server checks DROP before it looks for the table, so a user without DROP
            // stops here, before it creates a scratch table it could not remove.
            $this->connection->exec("DROP TABLE IF EXISTS $probe, $moved");
            $this->connection->exec("CREATE TABLE $probe (`id` INT PRIMARY KEY, `parent` INT NULL, CONSTRAINT `crmrb__probe_fk` FOREIGN KEY (`parent`) REFERENCES $probe (`id`)) ENGINE=InnoDB");
            $this->connection->exec("INSERT INTO $probe (`id`, `parent`) VALUES (1, NULL)");
            $this->connection->exec("ALTER TABLE $probe DROP FOREIGN KEY `crmrb__probe_fk`");
            $this->connection->exec("RENAME TABLE $probe TO $moved");
            $this->connection->exec("ALTER TABLE $moved ADD CONSTRAINT `crmrb__probe_fk` FOREIGN KEY (`parent`) REFERENCES $moved (`id`)");
            $this->connection->exec("DROP TABLE $moved");
        } catch (\Throwable $e) {
            try {
                $this->connection->exec("DROP TABLE IF EXISTS $probe, $moved");
            } catch (\Throwable) {
                // The next restore or page load drops it.
            }

            throw new RestorePrivilegeException('The database user cannot move tables aside: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * @return array<string, string> name => 'BASE TABLE' or 'VIEW'
     */
    private function liveObjects(): array
    {
        $objects = [];
        foreach ($this->connection->query('SHOW FULL TABLES')->fetchAll(\PDO::FETCH_NUM) as [$name, $type]) {
            if (!str_starts_with((string) $name, self::PREFIX)) {
                $objects[(string) $name] = strtoupper((string) $type) === 'VIEW' ? 'VIEW' : 'BASE TABLE';
            }
        }

        return $objects;
    }

    /**
     * @param array<string, string> $objects
     */
    private function record(array $objects): void
    {
        $this->connection->exec('CREATE TABLE ' . self::quote(self::STATE) . ' (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `kind` VARCHAR(16) NOT NULL,
            `tbl` VARCHAR(64) NOT NULL,
            `name` VARCHAR(64) NOT NULL,
            `definition` LONGTEXT NOT NULL,
            `sql_mode` TEXT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $insert = $this->connection->prepare('INSERT INTO ' . self::quote(self::STATE) . ' (`kind`, `tbl`, `name`, `definition`, `sql_mode`) VALUES (?, ?, ?, ?, ?)');

        foreach ($objects as $name => $type) {
            $insert->execute([$type === 'VIEW' ? 'view' : 'table', $name, $name, '', null]);
        }
        foreach ($objects as $table => $type) {
            if ($type !== 'BASE TABLE') {
                continue;
            }
            $create = (string) $this->connection->query('SHOW CREATE TABLE ' . self::quote($table))->fetchColumn(1);
            preg_match_all('/^\s*(CONSTRAINT `((?:[^`]|``)+)` (FOREIGN KEY|CHECK) .*?),?$/m', $create, $constraints, PREG_SET_ORDER);
            foreach ($constraints as [, $definition, $name, $type]) {
                // MariaDB scopes CHECK names to their table; MySQL and both servers' foreign keys do not.
                if ($type === 'CHECK' && $this->isMariaDb) {
                    continue;
                }
                $insert->execute([$type === 'CHECK' ? 'check' : 'foreign key', $table, str_replace('``', '`', $name), $definition, null]);
            }
        }
        $triggers = $this->connection->prepare('SELECT `TRIGGER_NAME`, `EVENT_OBJECT_TABLE` FROM information_schema.TRIGGERS WHERE `TRIGGER_SCHEMA` = ? ORDER BY `EVENT_OBJECT_TABLE`, `ACTION_ORDER`');
        $triggers->execute([$this->database]);
        foreach ($triggers->fetchAll(\PDO::FETCH_NUM) as [$trigger, $table]) {
            $create = $this->connection->query('SHOW CREATE TRIGGER ' . self::quote($trigger))->fetch(\PDO::FETCH_ASSOC);
            $insert->execute(['trigger', $table, $trigger, $create['SQL Original Statement'], $create['sql_mode']]);
        }
    }

    private function dropDatabaseWideNames(): void
    {
        foreach ($this->stateRows(['trigger']) as $row) {
            $this->connection->exec('DROP TRIGGER ' . self::quote($row['name']));
        }
        $drops = [];
        foreach ($this->stateRows(['foreign key', 'check']) as $row) {
            $drops[$row['tbl']][] = ($row['kind'] === 'check' ? 'DROP CHECK ' : 'DROP FOREIGN KEY ') . self::quote($row['name']);
        }
        foreach ($drops as $table => $clauses) {
            $this->connection->exec('ALTER TABLE ' . self::quote($table) . ' ' . implode(', ', $clauses));
        }
    }

    /**
     * @param array<int, array<string, ?string>> $rows
     */
    private function addBackDatabaseWideNames(array $rows): void
    {
        $present = [];
        $statement = $this->connection->prepare('SELECT `TABLE_NAME`, `CONSTRAINT_NAME` FROM information_schema.TABLE_CONSTRAINTS WHERE `CONSTRAINT_SCHEMA` = ?');
        $statement->execute([$this->database]);
        foreach ($statement->fetchAll(\PDO::FETCH_NUM) as [$table, $name]) {
            $present[$table . "\0" . $name] = true;
        }
        $adds = [];
        foreach ($rows as $row) {
            if (in_array($row['kind'], ['foreign key', 'check'], true) && !isset($present[$row['tbl'] . "\0" . $row['name']])) {
                $adds[$row['tbl']][] = 'ADD ' . $row['definition'];
            }
        }
        foreach ($adds as $table => $clauses) {
            $this->connection->exec('ALTER TABLE ' . self::quote($table) . ' ' . implode(', ', $clauses));
        }

        $existing = $this->connection->prepare('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE `TRIGGER_SCHEMA` = ? AND `TRIGGER_NAME` = ?');
        foreach ($rows as $row) {
            if ($row['kind'] !== 'trigger') {
                continue;
            }
            $existing->execute([$this->database, $row['name']]);
            if ((int) $existing->fetchColumn() > 0) {
                continue;
            }
            $sqlMode = $this->connection->query('SELECT @@SESSION.sql_mode')->fetchColumn();
            $this->connection->prepare('SET SESSION sql_mode = ?')->execute([$row['sql_mode']]);
            try {
                $this->connection->exec($row['definition']);
            } catch (\PDOException $e) {
                // Only an account with SET_USER_ID (SUPER on MariaDB) may name another definer.
                if (!str_contains($e->getMessage(), '1227')) {
                    throw $e;
                }
                $this->connection->exec(preg_replace('/\bDEFINER\s*=\s*\S+\s+/i', '', (string) $row['definition'], 1));
            } finally {
                $this->connection->prepare('SET SESSION sql_mode = ?')->execute([$sqlMode]);
            }
        }
    }

    /**
     * @param string[] $kinds
     *
     * @return array<int, array<string, ?string>>
     */
    private function stateRows(array $kinds): array
    {
        $rows = $this->connection->query('SELECT `kind`, `tbl`, `name` FROM ' . self::quote(self::STATE) . ' ORDER BY `id`')->fetchAll(\PDO::FETCH_ASSOC);

        return array_values(array_filter($rows, static fn (array $row): bool => in_array($row['kind'], $kinds, true)));
    }

    private function dropSetAside(): void
    {
        $this->connection->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($this->namesOf('VIEW', true) as $view) {
                $this->connection->exec('DROP VIEW ' . self::quote($view));
            }
            foreach ($this->namesOf('BASE TABLE', true) as $table) {
                $this->connection->exec('DROP TABLE ' . self::quote($table));
            }
        } finally {
            $this->connection->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    /**
     * @return string[] names of that type with (or without) the set-aside prefix
     */
    private function namesOf(string $type, bool $setAside): array
    {
        $names = [];
        foreach ($this->connection->query('SHOW FULL TABLES')->fetchAll(\PDO::FETCH_NUM) as [$name, $objectType]) {
            $isView = strtoupper((string) $objectType) === 'VIEW';
            if ($isView === ($type === 'VIEW') && str_starts_with((string) $name, self::PREFIX) === $setAside) {
                $names[] = (string) $name;
            }
        }

        return $names;
    }

    private function exists(string $name): bool
    {
        $statement = $this->connection->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE `TABLE_SCHEMA` = ? AND `TABLE_NAME` = ?');
        $statement->execute([$this->database, $name]);

        return (int) $statement->fetchColumn() > 0;
    }

    /**
     * A dump leaves its session behind: an open transaction, LOCK TABLES, autocommit off,
     * even another database selected with USE.
     */
    private function resetConnection(string $transactionEnd): void
    {
        $this->connection->exec($transactionEnd);
        $this->connection->exec('UNLOCK TABLES');
        $this->connection->exec('SET autocommit = 1');
        $this->connection->exec('USE ' . self::quote($this->database));
    }

    private static function quote(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }
}
