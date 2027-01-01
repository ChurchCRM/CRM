-- Add optional event_offering_amount column to events_event (#261).
SET @has_col := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'events_event'
      AND COLUMN_NAME = 'event_offering_amount'
);
SET @sql := IF(
    @has_col = 0,
    'ALTER TABLE `events_event` ADD COLUMN `event_offering_amount` decimal(10,2) DEFAULT NULL AFTER `event_ministry_id`',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
