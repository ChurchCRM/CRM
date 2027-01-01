-- Add per_IsGuardian flag to person_per for kiosk checkout pickup approval (#8850).
SET @has_col := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'person_per'
      AND COLUMN_NAME = 'per_IsGuardian'
);
SET @sql := IF(
    @has_col = 0,
    'ALTER TABLE `person_per` ADD COLUMN `per_IsGuardian` tinyint(1) unsigned NOT NULL DEFAULT 0 AFTER `per_NeedsReview`',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
