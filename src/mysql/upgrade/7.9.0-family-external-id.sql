SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='family_fam' AND COLUMN_NAME='fam_ExternalID')=0,
    'ALTER TABLE `family_fam` ADD COLUMN `fam_ExternalID` varchar(50) default NULL, ADD INDEX `idx_fam_ExternalID` (`fam_ExternalID`)',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;
