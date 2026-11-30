<?php

// UUID v4 uses random bytes with fixed version and variant bits.
$randomGuid = <<<'SQL'
    LOWER(CONCAT_WS('-', HEX(RANDOM_BYTES(4)), HEX(RANDOM_BYTES(2)),
        CONCAT('4', SUBSTRING(HEX(RANDOM_BYTES(2)), 2)),
        CONCAT(HEX(128 | (ORD(RANDOM_BYTES(1)) & 63)), HEX(RANDOM_BYTES(1))), HEX(RANDOM_BYTES(6))))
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
    $index = $prefix . '_guid_uidx';
    $type = 'CHAR(36) CHARACTER SET ascii';
    $guidColumn->execute([$table, $column]);
    $nullable = $guidColumn->fetchColumn();
    $guidColumn->closeCursor();
    if ($nullable === null) {
        $connection->exec("ALTER TABLE `$table` ADD COLUMN `$column` $type DEFAULT NULL");
    }

    $connection->exec("UPDATE `$table` SET `$column` = $randomGuid WHERE `$column` IS NULL OR `$column` = ''");

    $changes = [];
    if ($nullable !== 'NO') {
        $changes[] = "MODIFY COLUMN `$column` $type NOT NULL DEFAULT ($randomGuid)";
    }
    $guidIndex->execute([$table, $index]);
    if ((int) $guidIndex->fetchColumn() === 0) {
        $changes[] = "ADD UNIQUE KEY `$index` (`$column`)";
    }
    $guidIndex->closeCursor();
    if ($changes !== []) {
        $connection->exec("ALTER TABLE `$table` " . implode(', ', $changes));
    }
}
