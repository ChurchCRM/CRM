-- Person envelopes use the same range as family envelopes (signed MEDIUMINT,
-- 0 through 8388607). NULL and 0 both mean this person has no envelope.
-- Existing numbers are kept. Re-running is safe: MODIFY to the same type is a no-op,
-- and the index is created only when it is missing.

ALTER TABLE `person_per` MODIFY COLUMN `per_Envelope` mediumint(9) DEFAULT NULL;
ALTER TABLE `person_per` ADD INDEX IF NOT EXISTS `idx_per_Envelope` (`per_Envelope`);
