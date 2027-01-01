-- The person who approves a category's requests before Finance sees them.
-- One guarded ALTER adds the column and its index together, so it is safe to run again.

SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='expense_category_ecat' AND COLUMN_NAME='ecat_Approver_per_ID')=0,
    'ALTER TABLE `expense_category_ecat`
       ADD COLUMN `ecat_Approver_per_ID` mediumint(9) unsigned DEFAULT NULL,
       ADD KEY `expense_category_approver_idx` (`ecat_Approver_per_ID`)',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;
