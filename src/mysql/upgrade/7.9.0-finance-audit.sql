-- Giving RFC 0004 (GIV-03): append-only finance audit log.
--
-- Payment edits delete and re-insert rows and the app logs keep three days,
-- so nothing recorded who changed a gift or pledge, or what it was before.
-- FinanceAuditService writes one row per change with the rows before and after.

CREATE TABLE IF NOT EXISTS `finance_audit_faud` (
  `faud_ID`         bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `faud_Date`       datetime            NOT NULL,
  `faud_ActorPerId` int(11)             NOT NULL,
  `faud_Action`     varchar(40)         NOT NULL,
  `faud_EntityType` varchar(20)         NOT NULL,
  `faud_EntityId`   varchar(64)         NOT NULL,
  `faud_Before`     longtext            DEFAULT NULL,
  `faud_After`      longtext            DEFAULT NULL,
  PRIMARY KEY (`faud_ID`),
  KEY `idx_faud_Entity` (`faud_EntityType`, `faud_EntityId`),
  KEY `idx_faud_Date`   (`faud_Date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
