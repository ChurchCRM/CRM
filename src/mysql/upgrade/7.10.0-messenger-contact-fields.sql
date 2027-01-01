-- Telegram, MAX and VKontakte contact fields for people and families, plus Facebook for families (#14750).

SET @has_col := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'person_per' AND COLUMN_NAME = 'per_Telegram'
);
SET @sql := IF(
    @has_col = 0,
    'ALTER TABLE `person_per` ADD COLUMN `per_Telegram` varchar(255) DEFAULT NULL AFTER `per_LinkedIn`',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_col := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'person_per' AND COLUMN_NAME = 'per_Max'
);
SET @sql := IF(
    @has_col = 0,
    'ALTER TABLE `person_per` ADD COLUMN `per_Max` varchar(255) DEFAULT NULL AFTER `per_Telegram`',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_col := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'person_per' AND COLUMN_NAME = 'per_VK'
);
SET @sql := IF(
    @has_col = 0,
    'ALTER TABLE `person_per` ADD COLUMN `per_VK` varchar(255) DEFAULT NULL AFTER `per_Max`',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_col := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'family_fam' AND COLUMN_NAME = 'fam_Facebook'
);
SET @sql := IF(
    @has_col = 0,
    'ALTER TABLE `family_fam` ADD COLUMN `fam_Facebook` varchar(255) DEFAULT NULL AFTER `fam_HomePhone`',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_col := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'family_fam' AND COLUMN_NAME = 'fam_Telegram'
);
SET @sql := IF(
    @has_col = 0,
    'ALTER TABLE `family_fam` ADD COLUMN `fam_Telegram` varchar(255) DEFAULT NULL AFTER `fam_Facebook`',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_col := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'family_fam' AND COLUMN_NAME = 'fam_Max'
);
SET @sql := IF(
    @has_col = 0,
    'ALTER TABLE `family_fam` ADD COLUMN `fam_Max` varchar(255) DEFAULT NULL AFTER `fam_Telegram`',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @has_col := (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'family_fam' AND COLUMN_NAME = 'fam_VK'
);
SET @sql := IF(
    @has_col = 0,
    'ALTER TABLE `family_fam` ADD COLUMN `fam_VK` varchar(255) DEFAULT NULL AFTER `fam_Max`',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
