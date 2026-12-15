SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='person_per' AND COLUMN_NAME='per_ExternalID')=0,
    'ALTER TABLE `person_per` ADD COLUMN `per_ExternalID` varchar(50) default NULL, ADD INDEX `idx_per_ExternalID` (`per_ExternalID`)',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;
