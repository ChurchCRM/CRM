CREATE TABLE IF NOT EXISTS `canadian_gift_review_cgr` (
  `cgr_ID` int unsigned NOT NULL AUTO_INCREMENT,
  `cgr_FamID` mediumint(9) unsigned NOT NULL,
  `cgr_Year` smallint NOT NULL,
  `cgr_ReceivedOn` date NOT NULL,
  `cgr_GrossCents` bigint NOT NULL,
  `cgr_AdvantageCents` bigint DEFAULT NULL,
  `cgr_Description` varchar(500) NOT NULL,
  `cgr_Evidence` varchar(500) NOT NULL,
  `cgr_VerifiedBy` int NOT NULL,
  `cgr_VerifiedAt` datetime NOT NULL,
  PRIMARY KEY (`cgr_ID`),
  KEY `cgr_FamYear_idx` (`cgr_FamID`, `cgr_Year`),
  CONSTRAINT `cgr_FK_family` FOREIGN KEY (`cgr_FamID`) REFERENCES `family_fam` (`fam_ID`) ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `canadian_gift_source_cgs` (
  `cgs_PlgID` mediumint(9) NOT NULL,
  `cgs_GiftID` int unsigned NOT NULL,
  `cgs_Fingerprint` char(64) NOT NULL,
  PRIMARY KEY (`cgs_PlgID`),
  KEY `cgs_GiftID_idx` (`cgs_GiftID`),
  CONSTRAINT `cgs_FK_gift` FOREIGN KEY (`cgs_GiftID`) REFERENCES `canadian_gift_review_cgr` (`cgr_ID`) ON DELETE CASCADE,
  CONSTRAINT `cgs_FK_payment` FOREIGN KEY (`cgs_PlgID`) REFERENCES `pledge_plg` (`plg_plgID`) ON DELETE CASCADE
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
