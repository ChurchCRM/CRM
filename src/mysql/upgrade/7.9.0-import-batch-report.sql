SET @sql = IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'import_batch' AND COLUMN_NAME = 'report'),
    'DO 0',
    'ALTER TABLE `import_batch` ADD COLUMN `report` text DEFAULT NULL AFTER `record_counts`'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
