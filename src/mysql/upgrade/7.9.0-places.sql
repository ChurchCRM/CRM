SET @_sql = CONCAT(
    'ALTER TABLE `locations`
        MODIFY COLUMN `location_id` INT NOT NULL AUTO_INCREMENT,
        MODIFY COLUMN `location_address` VARCHAR(255) NOT NULL,
        MODIFY COLUMN `location_city` VARCHAR(255) NOT NULL,
        MODIFY COLUMN `location_phone` VARCHAR(45) NULL,
        MODIFY COLUMN `location_email` VARCHAR(255) NULL,
        MODIFY COLUMN `location_timzezone` VARCHAR(45) NULL',
    IF(EXISTS(
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'locations' AND COLUMN_NAME = 'is_active'
    ), '', ', ADD COLUMN `is_active` TINYINT(1) NOT NULL DEFAULT 1'),
    IF(EXISTS(
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'locations' AND COLUMN_NAME = 'show_address'
    ), '', ', ADD COLUMN `show_address` TINYINT(1) NOT NULL DEFAULT 1')
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;
