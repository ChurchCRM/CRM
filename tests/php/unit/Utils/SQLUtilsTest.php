<?php

declare(strict_types=1);

use ChurchCRM\Utils\SQLImportException;
use ChurchCRM\Utils\SQLUtils;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$sqlFile = tempnam(sys_get_temp_dir(), 'churchcrm-sql-import-');
if ($sqlFile === false) {
    throw new RuntimeException('Unable to create SQL import fixture.');
}
file_put_contents($sqlFile, 'SELECT missing_column;');

try {
    $connection = new class {
        public function query(string $sql): never
        {
            throw new PDOException("Unknown column 'missing_column'");
        }
    };

    $exception = Assert::exception(
        static fn () => SQLUtils::sqlImport($sqlFile, $connection),
        SQLImportException::class,
        'Cannot execute request to the database SELECT missing_column: Unknown column \'missing_column\'',
    );
    Assert::same("Unknown column 'missing_column'", $exception->getDatabaseError());
    Assert::type(PDOException::class, $exception->getPrevious());

    $silentConnection = new class extends PDO {
        public function __construct()
        {
        }

        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): false
        {
            return false;
        }

        public function errorInfo(): array
        {
            return ['42S22', 1054, "Unknown column 'missing_column'"];
        }
    };

    $exception = Assert::exception(static fn () => SQLUtils::sqlImport($sqlFile, $silentConnection), SQLImportException::class);
    Assert::same("Unknown column 'missing_column'", $exception->getDatabaseError());
} finally {
    unlink($sqlFile);
}

$sqlFile = tempnam(sys_get_temp_dir(), 'churchcrm-sql-import-');
if ($sqlFile === false) {
    throw new RuntimeException('Unable to create SQL import fixture.');
}
file_put_contents($sqlFile, "ALTER TABLE a ADD COLUMN b int;\nALTER TABLE c ADD COLUMN d int\n");

try {
    $recorder = new class {
        /** @var list<string> */
        public array $queries = [];

        public function query(string $sql): bool
        {
            $this->queries[] = $sql;

            return true;
        }
    };

    SQLUtils::sqlImport($sqlFile, $recorder);
    Assert::same(
        ['ALTER TABLE a ADD COLUMN b int', 'ALTER TABLE c ADD COLUMN d int'],
        $recorder->queries,
    );

    $recorder->queries = [];
    SQLUtils::sqlImport($sqlFile, $recorder, true);
    Assert::same(
        [
            'SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0',
            'ALTER TABLE a ADD COLUMN b int',
            'ALTER TABLE c ADD COLUMN d int',
            'SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS',
        ],
        $recorder->queries,
    );
} finally {
    unlink($sqlFile);
}
