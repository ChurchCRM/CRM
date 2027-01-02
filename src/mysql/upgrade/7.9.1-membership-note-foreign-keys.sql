-- #13865: group memberships, group property definitions and note owners point at rows that exist.
--
-- 7.9.1-membership-note-foreign-keys-report.php logs every reference this file repairs
-- before it runs. Rows that deleting their person, family or group removes are deleted
-- here: memberships, property definitions, and the automatic create and edit notes.
-- Every other note keeps its text, and an owner that no longer exists is cleared. An
-- owner of 0 becomes NULL. Then the foreign keys are added.
--
-- Safe to run again: the repairs find nothing, and each column change, index and
-- constraint is guarded with information_schema.

-- BEGIN: group memberships and property definitions follow their person and group
DELETE m FROM `person2group2role_p2g2r` m
LEFT JOIN `person_per` p ON p.`per_ID` = m.`p2g2r_per_ID`
LEFT JOIN `group_grp` g ON g.`grp_ID` = m.`p2g2r_grp_ID`
WHERE p.`per_ID` IS NULL OR g.`grp_ID` IS NULL;

DELETE d FROM `groupprop_master` d
LEFT JOIN `group_grp` g ON g.`grp_ID` = d.`grp_ID`
WHERE g.`grp_ID` IS NULL;

SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'person2group2role_p2g2r'
       AND INDEX_NAME = 'person2group2role_p2g2r_grp_idx') = 0,
    'ALTER TABLE `person2group2role_p2g2r` ADD KEY `person2group2role_p2g2r_grp_idx` (`p2g2r_grp_ID`)',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;

SET @_has_person = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'person2group2role_p2g2r'
      AND CONSTRAINT_NAME = 'fk_p2g2r_person' AND CONSTRAINT_TYPE = 'FOREIGN KEY');
SET @_has_group = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'person2group2role_p2g2r'
      AND CONSTRAINT_NAME = 'fk_p2g2r_group' AND CONSTRAINT_TYPE = 'FOREIGN KEY');
SET @_sql = CASE
    WHEN @_has_person = 0 AND @_has_group = 0 THEN
        'ALTER TABLE `person2group2role_p2g2r` ADD CONSTRAINT `fk_p2g2r_person` FOREIGN KEY (`p2g2r_per_ID`) REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE, ADD CONSTRAINT `fk_p2g2r_group` FOREIGN KEY (`p2g2r_grp_ID`) REFERENCES `group_grp` (`grp_ID`) ON DELETE CASCADE'
    WHEN @_has_person = 0 THEN
        'ALTER TABLE `person2group2role_p2g2r` ADD CONSTRAINT `fk_p2g2r_person` FOREIGN KEY (`p2g2r_per_ID`) REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE'
    WHEN @_has_group = 0 THEN
        'ALTER TABLE `person2group2role_p2g2r` ADD CONSTRAINT `fk_p2g2r_group` FOREIGN KEY (`p2g2r_grp_ID`) REFERENCES `group_grp` (`grp_ID`) ON DELETE CASCADE'
    ELSE 'DO 0'
END;
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;

SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.STATISTICS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'groupprop_master'
       AND INDEX_NAME = 'groupprop_master_grp_idx') = 0,
    'ALTER TABLE `groupprop_master` ADD KEY `groupprop_master_grp_idx` (`grp_ID`)',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;

SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
     WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'groupprop_master'
       AND CONSTRAINT_NAME = 'fk_groupprop_master_group' AND CONSTRAINT_TYPE = 'FOREIGN KEY') = 0,
    'ALTER TABLE `groupprop_master` ADD CONSTRAINT `fk_groupprop_master_group` FOREIGN KEY (`grp_ID`) REFERENCES `group_grp` (`grp_ID`) ON DELETE CASCADE',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;
-- END: group memberships and property definitions follow their person and group

-- BEGIN: note owners exist
SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'note_nte'
       AND COLUMN_NAME IN ('nte_per_ID', 'nte_fam_ID') AND IS_NULLABLE = 'NO') > 0,
    'ALTER TABLE `note_nte` MODIFY `nte_per_ID` mediumint(8) unsigned DEFAULT NULL, MODIFY `nte_fam_ID` mediumint(8) unsigned DEFAULT NULL',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;

UPDATE `note_nte` SET `nte_per_ID` = NULL WHERE `nte_per_ID` = 0;
UPDATE `note_nte` SET `nte_fam_ID` = NULL WHERE `nte_fam_ID` = 0;

DELETE n FROM `note_nte` n
LEFT JOIN `person_per` p ON p.`per_ID` = n.`nte_per_ID`
LEFT JOIN `family_fam` f ON f.`fam_ID` = n.`nte_fam_ID`
WHERE n.`nte_Type` IN ('create', 'edit')
  AND ((n.`nte_per_ID` IS NOT NULL AND p.`per_ID` IS NULL) OR (n.`nte_fam_ID` IS NOT NULL AND f.`fam_ID` IS NULL));

UPDATE `note_nte` n
LEFT JOIN `person_per` p ON p.`per_ID` = n.`nte_per_ID`
SET n.`nte_per_ID` = NULL
WHERE n.`nte_per_ID` IS NOT NULL AND p.`per_ID` IS NULL;

UPDATE `note_nte` n
LEFT JOIN `family_fam` f ON f.`fam_ID` = n.`nte_fam_ID`
SET n.`nte_fam_ID` = NULL
WHERE n.`nte_fam_ID` IS NOT NULL AND f.`fam_ID` IS NULL;

SET @_has_person = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'note_nte'
      AND CONSTRAINT_NAME = 'fk_nte_person' AND CONSTRAINT_TYPE = 'FOREIGN KEY');
SET @_has_family = (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'note_nte'
      AND CONSTRAINT_NAME = 'fk_nte_family' AND CONSTRAINT_TYPE = 'FOREIGN KEY');
SET @_sql = CASE
    WHEN @_has_person = 0 AND @_has_family = 0 THEN
        'ALTER TABLE `note_nte` ADD CONSTRAINT `fk_nte_person` FOREIGN KEY (`nte_per_ID`) REFERENCES `person_per` (`per_ID`) ON DELETE RESTRICT, ADD CONSTRAINT `fk_nte_family` FOREIGN KEY (`nte_fam_ID`) REFERENCES `family_fam` (`fam_ID`) ON DELETE RESTRICT'
    WHEN @_has_person = 0 THEN
        'ALTER TABLE `note_nte` ADD CONSTRAINT `fk_nte_person` FOREIGN KEY (`nte_per_ID`) REFERENCES `person_per` (`per_ID`) ON DELETE RESTRICT'
    WHEN @_has_family = 0 THEN
        'ALTER TABLE `note_nte` ADD CONSTRAINT `fk_nte_family` FOREIGN KEY (`nte_fam_ID`) REFERENCES `family_fam` (`fam_ID`) ON DELETE RESTRICT'
    ELSE 'DO 0'
END;
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;
-- END: note owners exist
