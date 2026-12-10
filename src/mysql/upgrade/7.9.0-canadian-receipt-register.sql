-- Canadian official donation receipt register (#11254).
--
-- Each issued receipt keeps its serial, an immutable snapshot of what it says,
-- and the SHA-256 of the retained original PDF. Coverage rows tie a receipt to
-- the payments it receipts; the unique active columns stop two active receipts
-- from covering one payment or one family's year. Nothing here references a
-- payment by foreign key, and a deleted family only clears the family link, so
-- deleting donations or families never erases receipt evidence.

CREATE TABLE IF NOT EXISTS `canadian_receipt_cdr` (
  `cdr_ID`              int(11) unsigned     NOT NULL AUTO_INCREMENT,
  `cdr_Serial`          varchar(40)          NOT NULL,
  `cdr_FamID`           mediumint(9) unsigned DEFAULT NULL,
  `cdr_Year`            smallint(6)          NOT NULL,
  `cdr_Kind`            varchar(10)          NOT NULL,
  `cdr_Origin`          varchar(10)          NOT NULL,
  `cdr_Revision`        smallint(6)          NOT NULL DEFAULT 1,
  `cdr_State`           varchar(10)          NOT NULL,
  `cdr_ActiveAnnualKey` varchar(24)          DEFAULT NULL,
  `cdr_DonorName`       varchar(300)         NOT NULL,
  `cdr_Snapshot`        longtext             NOT NULL,
  `cdr_GrossCents`      bigint(20)           NOT NULL,
  `cdr_AdvantageCents`  bigint(20)           NOT NULL DEFAULT 0,
  `cdr_EligibleCents`   bigint(20)           NOT NULL,
  `cdr_IssueDate`       date                 NOT NULL,
  `cdr_Signer`          varchar(255)         NOT NULL DEFAULT '',
  `cdr_SignatureSha256` char(64)             DEFAULT NULL,
  `cdr_TemplateVersion` varchar(20)          NOT NULL,
  `cdr_ReplacesID`      int(11) unsigned     DEFAULT NULL,
  `cdr_ReplaceReason`   varchar(500)         DEFAULT NULL,
  `cdr_PreparedBy`      int(11)              NOT NULL,
  `cdr_PreparedAt`      datetime             NOT NULL,
  `cdr_IssuedBy`        int(11)              DEFAULT NULL,
  `cdr_IssuedAt`        datetime             DEFAULT NULL,
  `cdr_CancelledBy`     int(11)              DEFAULT NULL,
  `cdr_CancelledAt`     datetime             DEFAULT NULL,
  `cdr_CancelReason`    varchar(500)         DEFAULT NULL,
  `cdr_PdfRef`          varchar(120)         DEFAULT NULL,
  `cdr_PdfSha256`       char(64)             DEFAULT NULL,
  `cdr_IdempotencyKey`  char(64)             DEFAULT NULL,
  `cdr_Evidence`        varchar(1000)        DEFAULT NULL,
  PRIMARY KEY (`cdr_ID`),
  UNIQUE KEY `cdr_Serial_uidx` (`cdr_Serial`),
  UNIQUE KEY `cdr_ActiveAnnualKey_uidx` (`cdr_ActiveAnnualKey`),
  UNIQUE KEY `cdr_IdempotencyKey_uidx` (`cdr_IdempotencyKey`),
  KEY `cdr_FamYear_idx` (`cdr_FamID`, `cdr_Year`),
  KEY `cdr_Year_idx` (`cdr_Year`),
  KEY `cdr_ReplacesID_idx` (`cdr_ReplacesID`),
  CONSTRAINT `canadian_receipt_cdr_FK_family` FOREIGN KEY (`cdr_FamID`)
    REFERENCES `family_fam` (`fam_ID`) ON DELETE SET NULL,
  CONSTRAINT `canadian_receipt_cdr_FK_replaces` FOREIGN KEY (`cdr_ReplacesID`)
    REFERENCES `canadian_receipt_cdr` (`cdr_ID`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `canadian_receipt_source_cdrs` (
  `cdrs_ID`          int(11) unsigned NOT NULL AUTO_INCREMENT,
  `cdrs_cdr_ID`      int(11) unsigned NOT NULL,
  `cdrs_plg_ID`      mediumint(9)     NOT NULL,
  `cdrs_ActivePlgID` mediumint(9)     DEFAULT NULL,
  `cdrs_GroupKey`    varchar(64)      DEFAULT NULL,
  `cdrs_Date`        date             DEFAULT NULL,
  `cdrs_Cents`       bigint(20)       NOT NULL,
  PRIMARY KEY (`cdrs_ID`),
  UNIQUE KEY `cdrs_ActivePlgID_uidx` (`cdrs_ActivePlgID`),
  KEY `cdrs_cdr_ID_idx` (`cdrs_cdr_ID`),
  KEY `cdrs_plg_ID_idx` (`cdrs_plg_ID`),
  CONSTRAINT `canadian_receipt_source_cdrs_FK_receipt` FOREIGN KEY (`cdrs_cdr_ID`)
    REFERENCES `canadian_receipt_cdr` (`cdr_ID`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `canadian_receipt_event_cdre` (
  `cdre_ID`         bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `cdre_cdr_ID`     int(11) unsigned    DEFAULT NULL,
  `cdre_Year`       smallint(6)         DEFAULT NULL,
  `cdre_Date`       datetime            NOT NULL,
  `cdre_ActorPerId` int(11)             NOT NULL,
  `cdre_Action`     varchar(20)         NOT NULL,
  `cdre_Detail`     varchar(500)        DEFAULT NULL,
  PRIMARY KEY (`cdre_ID`),
  KEY `cdre_cdr_ID_idx` (`cdre_cdr_ID`),
  KEY `cdre_Date_idx` (`cdre_Date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `canadian_receipt_year_cdry` (
  `cdry_Year`         smallint(6)   NOT NULL,
  `cdry_ReconciledBy` int(11)       NOT NULL,
  `cdry_ReconciledAt` datetime      NOT NULL,
  `cdry_Note`         varchar(1000) DEFAULT NULL,
  PRIMARY KEY (`cdry_Year`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
