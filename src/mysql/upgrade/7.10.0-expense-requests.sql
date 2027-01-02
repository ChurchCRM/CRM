-- A request from a person who paid for the church: who asked, their family then, and how to pay them.
-- One guarded ALTER adds the columns and indexes together, so it is safe to run again.

SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='expense_exp' AND COLUMN_NAME='exp_per_ID')=0,
    'ALTER TABLE `expense_exp`
       ADD COLUMN `exp_per_ID` mediumint(9) unsigned DEFAULT NULL,
       ADD COLUMN `exp_fam_ID` mediumint(9) unsigned DEFAULT NULL,
       ADD COLUMN `exp_PayTo` varchar(255) DEFAULT NULL,
       ADD KEY `expense_person_idx` (`exp_per_ID`),
       ADD KEY `expense_family_idx` (`exp_fam_ID`)',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;
