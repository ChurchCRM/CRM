-- Add optional API key expiry and last-used timestamp tracking (#11497).
-- Existing keys keep NULL expiry (non-expiring) and NULL last-used time.
-- BEGIN: API key expiry and last-used timestamps

SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_usr' AND COLUMN_NAME = 'usr_apiKeyExpiresAt') = 0,
    'ALTER TABLE `user_usr` ADD COLUMN `usr_apiKeyExpiresAt` TIMESTAMP NULL DEFAULT NULL AFTER `usr_apiKeyPrefix`',
    'DO 0'
);
PREPARE _ak FROM @_sql;
EXECUTE _ak;
DEALLOCATE PREPARE _ak;

SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_usr' AND COLUMN_NAME = 'usr_apiKeyLastUsedAt') = 0,
    'ALTER TABLE `user_usr` ADD COLUMN `usr_apiKeyLastUsedAt` TIMESTAMP NULL DEFAULT NULL AFTER `usr_apiKeyExpiresAt`',
    'DO 0'
);
PREPARE _ak FROM @_sql;
EXECUTE _ak;
DEALLOCATE PREPARE _ak;

-- END: API key expiry and last-used timestamps
