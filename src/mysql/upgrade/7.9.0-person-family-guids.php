<?php

use Ramsey\Uuid\Uuid;

// MariaDB before 10.10 has no RANDOM_BYTES(), so GUIDs come from PHP's CSPRNG. The column
// default is a portable UUIDv4-shaped fallback for raw SQL inserts; the ORM always sets its own.
$fallbackGuid = <<<'SQL'
    CONCAT_WS('-', SUBSTRING(SHA2(CONCAT(UUID(), RAND()), 256), 1, 8),
        SUBSTRING(SHA2(CONCAT(UUID(), RAND()), 256), 1, 4),
        CONCAT('4', SUBSTRING(SHA2(CONCAT(UUID(), RAND()), 256), 1, 3)),
        CONCAT(SUBSTRING('89ab', 1 + FLOOR(RAND() * 4), 1), SUBSTRING(SHA2(CONCAT(UUID(), RAND()), 256), 1, 3)),
        SUBSTRING(SHA2(CONCAT(UUID(), RAND()), 256), 1, 12))
    SQL;

$guidColumn = $connection->prepare(
    'SELECT MAX(IS_NULLABLE) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
);
$guidIndex = $connection->prepare(
    'SELECT COUNT(*) FROM information_schema.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?'
);

foreach (['person_per' => 'per', 'family_fam' => 'fam'] as $table => $prefix) {
    $column = $prefix . '_Guid';
    $idColumn = $prefix . '_ID';
    $index = $prefix . '_guid_uidx';
    $type = 'CHAR(36) CHARACTER SET ascii';
    $guidColumn->execute([$table, $column]);
    $nullable = $guidColumn->fetchColumn();
    $guidColumn->closeCursor();
    if ($nullable === null) {
        $connection->exec("ALTER TABLE `$table` ADD COLUMN `$column` $type DEFAULT NULL");
    }

    $missing = $connection->query("SELECT `$idColumn` FROM `$table` WHERE `$column` IS NULL OR `$column` = ''")
        ->fetchAll(PDO::FETCH_COLUMN);
    $fill = $connection->prepare("UPDATE `$table` SET `$column` = ? WHERE `$idColumn` = ?");
    // Commit in batches so a large backfill does not hold every row lock until the end.
    foreach (array_chunk($missing, 1000) as $ids) {
        $connection->beginTransaction();
        try {
            foreach ($ids as $id) {
                $fill->execute([Uuid::uuid4()->toString(), $id]);
            }
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    $changes = [];
    if ($nullable !== 'NO') {
        $changes[] = "MODIFY COLUMN `$column` $type NOT NULL DEFAULT ($fallbackGuid)";
    }
    $guidIndex->execute([$table, $index]);
    if ((int) $guidIndex->fetchColumn() === 0) {
        $changes[] = "ADD UNIQUE KEY `$index` (`$column`)";
    }
    $guidIndex->closeCursor();

    // Rows inserted while the snapshot backfill ran can still have a NULL GUID.
    // Fill any that remain, in the same transaction as the NOT NULL alter.
    $connection->beginTransaction();
    try {
        $missing = $connection->query("SELECT `$idColumn` FROM `$table` WHERE `$column` IS NULL OR `$column` = ''")
            ->fetchAll(PDO::FETCH_COLUMN);
        foreach (array_chunk($missing, 1000) as $ids) {
            foreach ($ids as $id) {
                $fill->execute([Uuid::uuid4()->toString(), $id]);
            }
        }
        if ($changes !== []) {
            $connection->exec("ALTER TABLE `$table` " . implode(', ', $changes));
            // ALTER TABLE implicit-commits on MySQL/MariaDB.
        } elseif ($connection->inTransaction()) {
            $connection->commit();
        }
    } catch (\Throwable $e) {
        if ($connection->inTransaction()) {
            $connection->rollBack();
        }
        throw $e;
    }
}
