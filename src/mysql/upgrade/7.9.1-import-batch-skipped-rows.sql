SET @sql = IF(
    (SELECT LOWER(COLUMN_TYPE) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'import_batch' AND COLUMN_NAME = 'report') = 'text',
    'ALTER TABLE `import_batch` MODIFY COLUMN `report` mediumtext DEFAULT NULL',
    'DO 0'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
