SET @_sql = IF(
    EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'property_pro' AND COLUMN_NAME = 'pro_Active'
    ),
    'DO 0',
    'ALTER TABLE `property_pro` ADD COLUMN `pro_Active` tinyint(1) NOT NULL DEFAULT 1'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;
