-- Giving RFC 0004 (GIV-05, #9313): a gift or pledge can be credited to a person.
--
-- plg_PerID is the person a row is credited to. NULL means the family as a
-- whole (plg_FamID set) or an anonymous gift (both NULL). A person's row also
-- carries the family they were in when it was recorded. There is no DB foreign
-- key, as elsewhere in this table; Person::preDelete() clears it.
-- An interrupted upgrade can rerun this script.
SET @pledge_perid_column_sql = (
    SELECT IF(
        COUNT(*) > 0,
        'SELECT 1',
        'ALTER TABLE `pledge_plg` ADD COLUMN `plg_PerID` mediumint(9) unsigned DEFAULT NULL AFTER `plg_FamID`'
    )
    FROM information_schema.columns
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'pledge_plg'
      AND COLUMN_NAME = 'plg_PerID'
);
PREPARE pledge_perid_column_stmt FROM @pledge_perid_column_sql;
EXECUTE pledge_perid_column_stmt;
DEALLOCATE PREPARE pledge_perid_column_stmt;

SET @pledge_perid_index_sql = (
    SELECT IF(
        COUNT(*) > 0,
        'SELECT 1',
        'ALTER TABLE `pledge_plg` ADD INDEX `idx_plg_PerID` (`plg_PerID`)'
    )
    FROM information_schema.statistics
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'pledge_plg'
      AND INDEX_NAME = 'idx_plg_PerID'
);
PREPARE pledge_perid_index_stmt FROM @pledge_perid_index_sql;
EXECUTE pledge_perid_index_stmt;
DEALLOCATE PREPARE pledge_perid_index_stmt;
