-- BEGIN: person family reference
SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'person_per' AND COLUMN_NAME = 'per_fam_ID' AND IS_NULLABLE = 'YES' AND DATA_TYPE = 'mediumint') = 0,
    'ALTER TABLE person_per MODIFY per_fam_ID mediumint(9) unsigned DEFAULT NULL',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;
UPDATE person_per SET per_fam_ID = NULL WHERE per_fam_ID = 0;
SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
     WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'person_per' AND CONSTRAINT_NAME = 'fk_person_family') = 0,
    'ALTER TABLE `person_per` ADD CONSTRAINT `fk_person_family` FOREIGN KEY (`per_fam_ID`) REFERENCES `family_fam` (`fam_ID`) ON DELETE SET NULL',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;

-- END: person family reference

-- BEGIN: person_custom
SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
     WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'person_custom' AND CONSTRAINT_NAME = 'fk_person_custom_owner') = 0,
    'ALTER TABLE `person_custom` MODIFY per_ID mediumint(9) unsigned NOT NULL, ADD CONSTRAINT `fk_person_custom_owner` FOREIGN KEY (`per_ID`) REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;

-- END: person_custom

-- BEGIN: family_custom
SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
     WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'family_custom' AND CONSTRAINT_NAME = 'fk_family_custom_owner') = 0,
    'ALTER TABLE `family_custom` MODIFY fam_ID mediumint(9) unsigned NOT NULL, ADD CONSTRAINT `fk_family_custom_owner` FOREIGN KEY (`fam_ID`) REFERENCES `family_fam` (`fam_ID`) ON DELETE CASCADE',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;

-- END: family_custom

-- BEGIN: whycame_why
SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
     WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'whycame_why' AND CONSTRAINT_NAME = 'fk_why_person') = 0,
    'ALTER TABLE `whycame_why` MODIFY why_per_ID mediumint(9) unsigned NOT NULL, ADD KEY why_person_idx (why_per_ID), ADD CONSTRAINT `fk_why_person` FOREIGN KEY (`why_per_ID`) REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;

-- END: whycame_why

-- BEGIN: property definitions
SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'propertytype_prt' AND COLUMN_NAME = 'prt_ID' AND COLUMN_TYPE LIKE '%unsigned%') = 0,
    'ALTER TABLE propertytype_prt MODIFY prt_ID mediumint(9) unsigned NOT NULL AUTO_INCREMENT',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;
SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
     WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'property_pro' AND CONSTRAINT_NAME = 'fk_property_type') = 0,
    'ALTER TABLE `property_pro` MODIFY pro_prt_ID mediumint(9) unsigned NOT NULL, ADD KEY property_type_idx (pro_prt_ID), ADD CONSTRAINT `fk_property_type` FOREIGN KEY (`pro_prt_ID`) REFERENCES `propertytype_prt` (`prt_ID`) ON DELETE RESTRICT',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;
SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
     WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'record2property_r2p' AND CONSTRAINT_NAME = 'fk_assignment_property') = 0,
    'ALTER TABLE `record2property_r2p` ADD KEY r2p_property_idx (r2p_pro_ID), ADD CONSTRAINT `fk_assignment_property` FOREIGN KEY (`r2p_pro_ID`) REFERENCES `property_pro` (`pro_ID`) ON DELETE CASCADE',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;

-- END: property definitions

-- BEGIN: user preferences
CREATE TABLE IF NOT EXISTS `userconfig_default` (
  `ucfg_id` int(11) NOT NULL default '0',
  `ucfg_name` varchar(50) NOT NULL default '',
  `ucfg_value` text,
  `ucfg_type` enum('text','number','date','boolean','textarea') NOT NULL default 'text',
  `ucfg_tooltip` text NOT NULL DEFAULT (''),
  `ucfg_permission` enum('FALSE','TRUE') NOT NULL default 'FALSE',
  `ucfg_cat` varchar(20) NOT NULL default '',
  PRIMARY KEY  (`ucfg_id`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
INSERT IGNORE INTO userconfig_default (ucfg_id, ucfg_name, ucfg_value, ucfg_type, ucfg_tooltip, ucfg_permission, ucfg_cat)
    SELECT ucfg_id, ucfg_name, ucfg_value, ucfg_type, ucfg_tooltip, ucfg_permission, ucfg_cat FROM userconfig_ucfg WHERE ucfg_per_id = 0;
DELETE FROM userconfig_ucfg WHERE ucfg_per_id = 0;
DELETE c FROM userconfig_ucfg c LEFT JOIN user_usr u ON c.ucfg_per_id = u.usr_per_ID WHERE u.usr_per_ID IS NULL;
SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
     WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'user_usr' AND CONSTRAINT_NAME = 'fk_user_person') = 0,
    'ALTER TABLE `user_usr` ADD CONSTRAINT `fk_user_person` FOREIGN KEY (`usr_per_ID`) REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;
SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
     WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'userconfig_ucfg' AND CONSTRAINT_NAME = 'fk_userconfig_user') = 0,
    'ALTER TABLE `userconfig_ucfg` ADD CONSTRAINT `fk_userconfig_user` FOREIGN KEY (`ucfg_per_id`) REFERENCES `user_usr` (`usr_per_ID`) ON DELETE CASCADE',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;

-- END: user preferences
