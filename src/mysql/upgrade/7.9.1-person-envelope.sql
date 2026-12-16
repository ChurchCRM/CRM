-- Person envelopes use the same range as family envelopes (signed MEDIUMINT,
-- 0 through 8388607). NULL and 0 both mean this person has no envelope.
-- Existing numbers are kept. MODIFY to the same type can run again.
-- information_schema works on MySQL and MariaDB (unlike ADD INDEX IF NOT EXISTS).

ALTER TABLE `person_per` MODIFY COLUMN `per_Envelope` mediumint(9) DEFAULT NULL;

SET @person_envelope_index_sql = (
    SELECT IF(
        COUNT(*) > 0,
        'SELECT 1',
        'ALTER TABLE `person_per` ADD INDEX `idx_per_Envelope` (`per_Envelope`)'
    )
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'person_per'
      AND INDEX_NAME = 'idx_per_Envelope'
);
PREPARE person_envelope_index_stmt FROM @person_envelope_index_sql;
EXECUTE person_envelope_index_stmt;
DEALLOCATE PREPARE person_envelope_index_stmt;
