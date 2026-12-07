SET @_sql = CONCAT_WS(', ',
    IF(EXISTS(
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'events_event' AND COLUMN_NAME = 'event_room'
    ), NULL, 'ADD COLUMN `event_room` VARCHAR(100) NULL AFTER `location_id`'),
    IF(EXISTS(
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'events_event' AND COLUMN_NAME = 'event_series_id'
    ), NULL, 'ADD COLUMN `event_series_id` CHAR(36) CHARACTER SET ascii NULL AFTER `event_room`, ADD KEY `event_series_idx` (`event_series_id`)')
);
SET @_sql = IF(@_sql = '', 'DO 0', CONCAT('ALTER TABLE `events_event` ', @_sql));
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;

CREATE TABLE IF NOT EXISTS `event_type_location_etl` (
  `etl_type_id` int(11) NOT NULL,
  `etl_location_id` int(11) NOT NULL,
  `etl_room` varchar(100) DEFAULT NULL,
  PRIMARY KEY (`etl_type_id`, `etl_location_id`),
  KEY `etl_location_idx` (`etl_location_id`),
  CONSTRAINT `fk_etl_type` FOREIGN KEY (`etl_type_id`)
      REFERENCES `event_types` (`type_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_etl_location` FOREIGN KEY (`etl_location_id`)
      REFERENCES `locations` (`location_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
