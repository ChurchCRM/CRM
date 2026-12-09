SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='person_per' AND COLUMN_NAME='per_Guid')=0,
    'ALTER TABLE `person_per` ADD COLUMN `per_Guid` char(36) CHARACTER SET ascii DEFAULT NULL, ADD UNIQUE KEY `per_guid_uidx` (`per_Guid`)',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;

SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='family_fam' AND COLUMN_NAME='fam_Guid')=0,
    'ALTER TABLE `family_fam` ADD COLUMN `fam_Guid` char(36) CHARACTER SET ascii DEFAULT NULL, ADD UNIQUE KEY `fam_guid_uidx` (`fam_Guid`)',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;
