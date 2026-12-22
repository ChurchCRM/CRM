-- The member's directory choice (#10869): left out of every church directory, or listed with
-- single details hidden. 0 keeps everyone listed with everything shown. The family's home phone
-- and addresses belong to the family and are set by its head of household.
SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='person_per' AND COLUMN_NAME='per_DirectoryOptOut')=0,
    'ALTER TABLE `person_per` ADD COLUMN `per_DirectoryOptOut` tinyint(1) unsigned NOT NULL default ''0'', ADD COLUMN `per_DirectoryHideAddress` tinyint(1) unsigned NOT NULL default ''0'', ADD COLUMN `per_DirectoryHideHomePhone` tinyint(1) unsigned NOT NULL default ''0'', ADD COLUMN `per_DirectoryHideCellPhone` tinyint(1) unsigned NOT NULL default ''0'', ADD COLUMN `per_DirectoryHideWorkPhone` tinyint(1) unsigned NOT NULL default ''0'', ADD COLUMN `per_DirectoryHideEmail` tinyint(1) unsigned NOT NULL default ''0'', ADD COLUMN `per_DirectoryHideWorkEmail` tinyint(1) unsigned NOT NULL default ''0'', ADD COLUMN `per_DirectoryHideBirthday` tinyint(1) unsigned NOT NULL default ''0'', ADD COLUMN `per_DirectoryHideWedding` tinyint(1) unsigned NOT NULL default ''0''',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;

SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='family_fam' AND COLUMN_NAME='fam_DirectoryHideAddress')=0,
    'ALTER TABLE `family_fam` ADD COLUMN `fam_DirectoryHideAddress` tinyint(1) unsigned NOT NULL default ''0'', ADD COLUMN `fam_DirectoryHideHomePhone` tinyint(1) unsigned NOT NULL default ''0''',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;
