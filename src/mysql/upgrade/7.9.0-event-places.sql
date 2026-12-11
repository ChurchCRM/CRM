SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'events_event' AND COLUMN_NAME = 'event_room') = 0,
    'ALTER TABLE `events_event` ADD COLUMN `event_room` VARCHAR(100) NULL AFTER `location_id`',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;
