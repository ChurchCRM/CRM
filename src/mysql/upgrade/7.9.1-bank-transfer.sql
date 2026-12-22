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
