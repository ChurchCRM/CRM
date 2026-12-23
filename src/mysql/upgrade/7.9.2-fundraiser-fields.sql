-- 7.5.0 shipped before 7.5.0-fundraiser-fields.sql was added to its step, so a database that
-- reached 7.5.0 never added these columns. This repeats it for them. Every column is added only when
-- it is missing, and a back-fill runs only when its own column was just created, so a database that
-- already has the columns and live fundraisers is left as it is.
SET @_fr_end_new = (SELECT COUNT(*) = 0 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fundraiser_fr' AND COLUMN_NAME = 'fr_EndDate');
SET @_fr_status_new = (SELECT COUNT(*) = 0 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fundraiser_fr' AND COLUMN_NAME = 'fr_Status');

SET @_sql = IF(@_fr_end_new, 'ALTER TABLE `fundraiser_fr` ADD COLUMN `fr_EndDate` date NULL AFTER `fr_EnteredDate`', 'DO 0');
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;

SET @_sql = IF(@_fr_status_new, 'ALTER TABLE `fundraiser_fr` ADD COLUMN `fr_Status` varchar(15) NULL DEFAULT ''Active'' AFTER `fr_EndDate`', 'DO 0');
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;

SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fundraiser_fr' AND COLUMN_NAME = 'fr_GoalAmount') = 0,
    'ALTER TABLE `fundraiser_fr` ADD COLUMN `fr_GoalAmount` decimal(10,2) NULL AFTER `fr_Status`',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;

SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fundraiser_fr' AND COLUMN_NAME = 'fr_Type') = 0,
    'ALTER TABLE `fundraiser_fr` ADD COLUMN `fr_Type` varchar(20) NULL DEFAULT ''Auction'' AFTER `fr_GoalAmount`',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;

SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fundraiser_fr' AND COLUMN_NAME = 'fr_fund_ID') = 0,
    'ALTER TABLE `fundraiser_fr` ADD COLUMN `fr_fund_ID` tinyint(3) NULL DEFAULT NULL AFTER `fr_Type`',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;

-- Back-fill only the columns this run created.
SET @_sql = IF(@_fr_end_new, 'UPDATE `fundraiser_fr` SET `fr_EndDate` = `fr_date` WHERE `fr_EndDate` IS NULL', 'DO 0');
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;

SET @_sql = IF(@_fr_status_new, 'UPDATE `fundraiser_fr` SET `fr_Status` = ''Closed'' WHERE `fr_EndDate` < CURDATE() AND `fr_Status` = ''Active''', 'DO 0');
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;
