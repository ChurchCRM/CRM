-- Add indexes for the per-page badge count and login-deletion check queries (#14029).
-- information_schema works on MySQL and MariaDB (unlike ADD INDEX IF NOT EXISTS).

SET @sql = (
    SELECT IF(
        COUNT(*) > 0,
        'SELECT 1',
        'ALTER TABLE `person_per` ADD INDEX `idx_per_BirthDate` (`per_BirthMonth`, `per_BirthDay`)'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'person_per'
      AND INDEX_NAME = 'idx_per_BirthDate'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = (
    SELECT IF(
        COUNT(*) > 0,
        'SELECT 1',
        'ALTER TABLE `person_per` ADD INDEX `idx_per_NeedsReview_EnteredBy` (`per_NeedsReview`, `per_EnteredBy`)'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'person_per'
      AND INDEX_NAME = 'idx_per_NeedsReview_EnteredBy'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = (
    SELECT IF(
        COUNT(*) > 0,
        'SELECT 1',
        'ALTER TABLE `deposit_dep` ADD INDEX `idx_dep_Closed` (`dep_Closed`)'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'deposit_dep'
      AND INDEX_NAME = 'idx_dep_Closed'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = (
    SELECT IF(
        COUNT(*) > 0,
        'SELECT 1',
        'ALTER TABLE `event_attend` ADD INDEX `idx_event_attend_checkout_checkin` (`checkout_date`, `checkin_date`)'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'event_attend'
      AND INDEX_NAME = 'idx_event_attend_checkout_checkin'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = (
    SELECT IF(
        COUNT(*) > 0,
        'SELECT 1',
        'ALTER TABLE `note_nte` ADD INDEX `idx_nte_EnteredBy` (`nte_EnteredBy`)'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'note_nte'
      AND INDEX_NAME = 'idx_nte_EnteredBy'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = (
    SELECT IF(
        COUNT(*) > 0,
        'SELECT 1',
        'ALTER TABLE `note_nte` ADD INDEX `idx_nte_EditedBy` (`nte_EditedBy`)'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'note_nte'
      AND INDEX_NAME = 'idx_nte_EditedBy'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
