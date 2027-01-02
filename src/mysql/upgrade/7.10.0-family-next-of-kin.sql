-- Next of kin is directional. famrel_NextOfKin means the related family is
-- next of kin for famrel_fam_ID. famrel_ReverseNextOfKin is the other way.
-- Each ADD is guarded so a re-run after a partial apply is safe on MySQL and MariaDB.

SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'family_relationship_famrel' AND COLUMN_NAME = 'famrel_NextOfKin') = 0,
    'ALTER TABLE `family_relationship_famrel` ADD COLUMN `famrel_NextOfKin` tinyint(1) unsigned NOT NULL DEFAULT 0 AFTER `famrel_type`',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;

SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'family_relationship_famrel' AND COLUMN_NAME = 'famrel_ReverseNextOfKin') = 0,
    'ALTER TABLE `family_relationship_famrel` ADD COLUMN `famrel_ReverseNextOfKin` tinyint(1) unsigned NOT NULL DEFAULT 0 AFTER `famrel_NextOfKin`',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;
