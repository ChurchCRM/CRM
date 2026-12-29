-- groupprop_master gets a primary key: the ORM cannot load rows of a table without one.
-- information_schema works on MySQL and MariaDB (unlike ADD COLUMN IF NOT EXISTS).

SET @sql = (
    SELECT IF(
        COUNT(*) > 0,
        'SELECT 1',
        'ALTER TABLE `groupprop_master` ADD COLUMN `prop_pk` int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY'
    )
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'groupprop_master'
      AND COLUMN_NAME = 'prop_pk'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
