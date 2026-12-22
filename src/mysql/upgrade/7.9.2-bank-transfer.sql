-- 7.9.1 shipped before 7.9.1-bank-transfer.sql was added to its step, so a database that
-- reached 7.9.1 never ran it. This repeats it for them. Both statements are safe to run again:
-- the enum keeps every value it had, and the column is added only when it is missing.
ALTER TABLE `pledge_plg` MODIFY `plg_method` enum('CREDITCARD','CHECK','CASH','BANKDRAFT','TRANSFER') DEFAULT NULL;

SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='pledge_plg' AND COLUMN_NAME='plg_TransferReference')=0,
    'ALTER TABLE `pledge_plg` ADD COLUMN `plg_TransferReference` varchar(255) DEFAULT NULL AFTER `plg_CheckNo`',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;
