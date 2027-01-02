-- A request the member keeps as their own donation instead of being paid back.

SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='expense_exp' AND COLUMN_NAME='exp_Donate')=0,
    'ALTER TABLE `expense_exp` ADD COLUMN `exp_Donate` tinyint(1) NOT NULL DEFAULT 0',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;
