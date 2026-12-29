-- API keys were stored in plain text, so a database dump or backup handed out working
-- credentials (#11495). usr_apiKey now holds the SHA-256 of the key and usr_apiKeyPrefix
-- keeps its first 8 characters for display. Existing keys are hashed in place and keep
-- working. Rows that already have a prefix are skipped, so running this again is safe.
-- BEGIN: hash API keys

SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_usr' AND COLUMN_NAME = 'usr_apiKeyPrefix') = 0,
    'ALTER TABLE `user_usr` ADD COLUMN `usr_apiKeyPrefix` VARCHAR(16) DEFAULT NULL AFTER `usr_apiKey`',
    'DO 0'
);
PREPARE _ak FROM @_sql;
EXECUTE _ak;
DEALLOCATE PREPARE _ak;

-- MySQL evaluates SET left to right, so the prefix is read before the key is replaced.
UPDATE `user_usr`
   SET `usr_apiKeyPrefix` = LEFT(`usr_apiKey`, 8),
       `usr_apiKey` = SHA2(`usr_apiKey`, 256)
 WHERE `usr_apiKey` IS NOT NULL AND `usr_apiKeyPrefix` IS NULL;

-- END: hash API keys
