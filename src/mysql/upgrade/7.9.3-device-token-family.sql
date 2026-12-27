-- BEGIN: every token a remembered device replaced (#10878)
-- A replaced token used again signs its device out, so each one is kept by
-- hash for as long as its device row. The one-minute grace for parallel
-- requests is read from here too, which replaces the device row's single
-- previous-token slot. pdt_ReplacedAt is UTC.
CREATE TABLE IF NOT EXISTS `person_device_token_pdt` (
  `pdt_TokenHash`  char(64)  NOT NULL,
  `pdt_pdv_ID`     int(11)   NOT NULL,
  `pdt_ReplacedAt` datetime  NOT NULL,
  PRIMARY KEY (`pdt_TokenHash`),
  KEY `pdt_device_idx` (`pdt_pdv_ID`),
  CONSTRAINT `fk_pdt_device` FOREIGN KEY (`pdt_pdv_ID`)
      REFERENCES `person_device_pdv` (`pdv_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The previous-token slot holds church time, which SQL cannot turn into UTC,
-- so each copied token counts as replaced a minute before the upgrade: no
-- grace, and a later use signs its device out.
SET @_has_previous = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'person_device_pdv' AND COLUMN_NAME = 'pdv_PreviousTokenHash'
);

SET @_sql = IF(
    @_has_previous > 0,
    'INSERT IGNORE INTO `person_device_token_pdt` (`pdt_TokenHash`, `pdt_pdv_ID`, `pdt_ReplacedAt`)
     SELECT `pdv_PreviousTokenHash`, `pdv_ID`, UTC_TIMESTAMP() - INTERVAL 60 SECOND
     FROM `person_device_pdv`
     WHERE `pdv_PreviousTokenHash` IS NOT NULL AND `pdv_RevokedAt` IS NULL',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;

SET @_sql = IF(
    @_has_previous > 0,
    'ALTER TABLE `person_device_pdv` DROP COLUMN `pdv_PreviousTokenHash`',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;

SET @_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'person_device_pdv' AND COLUMN_NAME = 'pdv_PreviousValidUntil') > 0,
    'ALTER TABLE `person_device_pdv` DROP COLUMN `pdv_PreviousValidUntil`',
    'DO 0'
);
PREPARE _s FROM @_sql;
EXECUTE _s;
DEALLOCATE PREPARE _s;
-- END: every token a remembered device replaced
