<?php

use ChurchCRM\Utils\LoggerUtils;
use Propel\Runtime\Propel;

// Optional zero references represent an unassigned value. Other missing parents
// require administrator review before any fundraiser data or schema changes.
(static function (): void {
    $db = Propel::getConnection();
    $logger = LoggerUtils::getAppLogger();
    $references = [
        // Child table, row ID, reference, parent table, parent ID, optional, type, constraint
        ['fundraiser_fr', 'fr_ID', 'fr_fund_ID', 'donationfund_fun', 'fun_ID', true, 'tinyint(3)', 'fk_fr_fund'],
        ['donateditem_di', 'di_ID', 'di_FR_ID', 'fundraiser_fr', 'fr_ID', false, 'mediumint(9) unsigned', 'fk_di_fundraiser'],
        ['donateditem_di', 'di_ID', 'di_donor_ID', 'person_per', 'per_ID', true, 'mediumint(9) unsigned', 'fk_di_donor'],
        ['donateditem_di', 'di_ID', 'di_buyer_ID', 'person_per', 'per_ID', true, 'mediumint(9) unsigned', 'fk_di_buyer'],
        ['paddlenum_pn', 'pn_ID', 'pn_fr_ID', 'fundraiser_fr', 'fr_ID', false, 'mediumint(9) unsigned', 'fk_pn_fundraiser'],
        ['paddlenum_pn', 'pn_ID', 'pn_per_ID', 'person_per', 'per_ID', true, 'mediumint(9) unsigned', 'fk_pn_person'],
        ['multibuy_mb', 'mb_ID', 'mb_per_ID', 'person_per', 'per_ID', false, 'mediumint(9) unsigned', 'fk_mb_person'],
        ['multibuy_mb', 'mb_ID', 'mb_item_ID', 'donateditem_di', 'di_ID', false, 'mediumint(9) unsigned', 'fk_mb_item'],
    ];

    $blocked = false;
    foreach ($references as [$table, $id, $column, $parent, $parentId, $optional]) {
        $zeroCount = (int) $db->query("SELECT COUNT(*) FROM `$table` WHERE `$column` = 0")->fetchColumn();
        $missing = $optional
            ? "c.`$column` IS NOT NULL AND c.`$column` <> 0 AND p.`$parentId` IS NULL"
            : "p.`$parentId` IS NULL";
        $rows = $db->query(
            "SELECT c.`$id` AS rowId, c.`$column` AS referenceId FROM `$table` c
             LEFT JOIN `$parent` p ON c.`$column` = p.`$parentId` WHERE $missing ORDER BY c.`$id`"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $logger->info('Fundraiser foreign keys: reference audit', [
            'table' => $table, 'column' => $column, 'zeroCount' => $zeroCount, 'danglingCount' => count($rows),
        ]);
        foreach ($rows as $row) {
            $logger->error('Fundraiser foreign keys: restore the missing parent or verify the correct reference before retrying', [
                'table' => $table, 'primaryKey' => $id, 'referenceColumn' => $column,
                'parentTable' => $parent, 'parentKey' => $parentId, ...$row,
            ]);
        }
        $blocked = $blocked || $rows !== [];
    }
    // Preserve existing sales that lost a paddle assignment, including their
    // current contribution to reports. These references still have valid parents.
    foreach ([
        'singleBuyerWithoutPaddle' => 'SELECT d.di_ID AS rowId, d.di_FR_ID AS fundraiserId, d.di_buyer_ID AS personId
            FROM donateditem_di d WHERE d.di_buyer_ID IS NOT NULL AND d.di_buyer_ID <> 0
            AND NOT EXISTS (SELECT 1 FROM paddlenum_pn p WHERE p.pn_fr_ID = d.di_FR_ID AND p.pn_per_ID = d.di_buyer_ID)',
        'multibuyWithoutPaddle' => 'SELECT m.mb_ID AS rowId, d.di_FR_ID AS fundraiserId, m.mb_per_ID AS personId
            FROM multibuy_mb m JOIN donateditem_di d ON d.di_ID = m.mb_item_ID
            WHERE NOT EXISTS (SELECT 1 FROM paddlenum_pn p WHERE p.pn_fr_ID = d.di_FR_ID AND p.pn_per_ID = m.mb_per_ID)',
    ] as $kind => $sql) {
        $rows = $db->query($sql)->fetchAll(\PDO::FETCH_ASSOC);
        $logger->info('Fundraiser foreign keys: paddle assignment audit', ['kind' => $kind, 'count' => count($rows)]);
        foreach ($rows as $row) {
            $logger->warning('Fundraiser foreign keys: verify the historical buyer number assignment', ['kind' => $kind, ...$row]);
        }
    }
    if ($blocked) {
        throw new \RuntimeException('Fundraiser foreign keys: unresolved references. See the application log for the affected tables, row IDs and missing parent IDs. Restore or verify the references before retrying.');
    }

    // DDL autocommits. Inspect each operation so an interrupted upgrade can be retried.
    foreach ($references as [$table, , $column, $parent, $parentId, $optional, $type, $constraint]) {
        $definition = $db->query(
            "SELECT DATA_TYPE, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table' AND COLUMN_NAME = '$column'"
        )->fetch(\PDO::FETCH_ASSOC);
        $nullable = $optional ? 'YES' : 'NO';
        $dataType = str_starts_with($type, 'tinyint') ? 'tinyint' : 'mediumint';
        if ($definition['DATA_TYPE'] !== $dataType
            || str_contains($definition['COLUMN_TYPE'], 'unsigned') !== str_contains($type, 'unsigned')
            || $definition['IS_NULLABLE'] !== $nullable
            || ($definition['COLUMN_DEFAULT'] !== null && $definition['COLUMN_DEFAULT'] !== 'NULL')
        ) {
            $nullClause = $optional ? 'DEFAULT NULL' : 'NOT NULL';
            $db->exec("ALTER TABLE `$table` MODIFY `$column` $type $nullClause");
        }
        if ($optional) {
            $db->exec("UPDATE `$table` SET `$column` = NULL WHERE `$column` = 0");
        }
        $index = "{$table}_{$column}_idx";
        if (!(int) $db->query(
            "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
             AND TABLE_NAME = '$table' AND INDEX_NAME = '$index'"
        )->fetchColumn()) {
            $db->exec("ALTER TABLE `$table` ADD KEY `$index` (`$column`)");
        }
        if (!(int) $db->query(
            "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()
             AND TABLE_NAME = '$table' AND CONSTRAINT_NAME = '$constraint' AND CONSTRAINT_TYPE = 'FOREIGN KEY'"
        )->fetchColumn()) {
            $db->exec("ALTER TABLE `$table` ADD CONSTRAINT `$constraint` FOREIGN KEY (`$column`) REFERENCES `$parent` (`$parentId`) ON DELETE RESTRICT");
        }
    }
})();
