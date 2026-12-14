CREATE TABLE IF NOT EXISTS `import_batch` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `source_file` varchar(255) NOT NULL,
  `record_counts` text DEFAULT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @sql = IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'donationfund_fun' AND COLUMN_NAME = 'import_batch_id'),
    'DO 0',
    'ALTER TABLE `donationfund_fun` ADD COLUMN `import_batch_id` int(10) unsigned DEFAULT NULL, ADD KEY `donationfund_fun_import_batch_idx` (`import_batch_id`)'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'event_attend' AND COLUMN_NAME = 'import_batch_id'),
    'DO 0',
    'ALTER TABLE `event_attend` ADD COLUMN `import_batch_id` int(10) unsigned DEFAULT NULL, ADD KEY `event_attend_import_batch_idx` (`import_batch_id`)'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'family_fam' AND COLUMN_NAME = 'import_batch_id'),
    'DO 0',
    'ALTER TABLE `family_fam` ADD COLUMN `import_batch_id` int(10) unsigned DEFAULT NULL, ADD KEY `family_fam_import_batch_idx` (`import_batch_id`)'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'group_grp' AND COLUMN_NAME = 'import_batch_id'),
    'DO 0',
    'ALTER TABLE `group_grp` ADD COLUMN `import_batch_id` int(10) unsigned DEFAULT NULL, ADD KEY `group_grp_import_batch_idx` (`import_batch_id`)'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'list_lst' AND COLUMN_NAME = 'import_batch_id'),
    'DO 0',
    'ALTER TABLE `list_lst` ADD COLUMN `import_batch_id` int(10) unsigned DEFAULT NULL, ADD KEY `list_lst_import_batch_idx` (`import_batch_id`)'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'person2group2role_p2g2r' AND COLUMN_NAME = 'import_batch_id'),
    'DO 0',
    'ALTER TABLE `person2group2role_p2g2r` ADD COLUMN `import_batch_id` int(10) unsigned DEFAULT NULL, ADD KEY `person2group2role_p2g2r_import_batch_idx` (`import_batch_id`)'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'person_per' AND COLUMN_NAME = 'import_batch_id'),
    'DO 0',
    'ALTER TABLE `person_per` ADD COLUMN `import_batch_id` int(10) unsigned DEFAULT NULL, ADD KEY `person_per_import_batch_idx` (`import_batch_id`)'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'pledge_plg' AND COLUMN_NAME = 'import_batch_id'),
    'DO 0',
    'ALTER TABLE `pledge_plg` ADD COLUMN `import_batch_id` int(10) unsigned DEFAULT NULL, ADD KEY `pledge_plg_import_batch_idx` (`import_batch_id`)'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'record2property_r2p' AND COLUMN_NAME = 'import_batch_id'),
    'DO 0',
    'ALTER TABLE `record2property_r2p` ADD COLUMN `import_batch_id` int(10) unsigned DEFAULT NULL, ADD KEY `record2property_r2p_import_batch_idx` (`import_batch_id`)'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
