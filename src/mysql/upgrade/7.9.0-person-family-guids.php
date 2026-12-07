<?php

// Add the record GUID columns (#12117) as nullable, with no default. Nothing is backfilled:
// an existing record keeps an empty GUID until its photo is first shown or changed, and the
// GUID is created at that moment and the photo copied to its GUID name then
// (ChurchCRM\dto\Photo). The unique index still applies; MariaDB and MySQL both allow any
// number of NULLs under it.

$guidColumn = $connection->prepare(
    'SELECT IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS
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
    $existing = $guidColumn->fetch(PDO::FETCH_ASSOC);
    $guidColumn->closeCursor();
    if ($existing === false) {
        $connection->exec("ALTER TABLE `$table` ADD COLUMN `$column` $type DEFAULT NULL");
    } elseif ($existing['IS_NULLABLE'] !== 'YES' || !in_array($existing['COLUMN_DEFAULT'], [null, 'NULL'], true)) {
        // MariaDB reports a NULL default as the string 'NULL'; MySQL as SQL NULL.
        // A pre-release build of this script left the column NOT NULL with a generated
        // default. Normalize it to the shipped shape; stored GUID values are kept.
        $connection->exec("ALTER TABLE `$table` MODIFY COLUMN `$column` $type DEFAULT NULL");
    }

    $guidIndex->execute([$table, $index]);
    $hasIndex = (int) $guidIndex->fetchColumn() > 0;
    $guidIndex->closeCursor();
    if (!$hasIndex) {
        $connection->exec("ALTER TABLE `$table` ADD UNIQUE KEY `$index` (`$column`)");
    }
}
