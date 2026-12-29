-- The welcome tour state of a Member Portal member (#12128).
SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='person_signin_psi' AND COLUMN_NAME='psi_FirstWalk')=0,
    'ALTER TABLE `person_signin_psi` ADD COLUMN `psi_FirstWalk` varchar(20) DEFAULT NULL',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;
