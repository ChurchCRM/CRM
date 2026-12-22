-- BEGIN: family relationships table
CREATE TABLE IF NOT EXISTS `family_relationship_famrel` (
  `famrel_ID` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `famrel_fam_ID` mediumint(9) unsigned NOT NULL,
  `famrel_related_fam_ID` mediumint(9) unsigned NOT NULL,
  `famrel_type` varchar(20) NOT NULL,
  PRIMARY KEY (`famrel_ID`),
  UNIQUE KEY `famrel_pair_uidx` (`famrel_fam_ID`, `famrel_related_fam_ID`),
  KEY `famrel_related_fam_idx` (`famrel_related_fam_ID`),
  CONSTRAINT `fk_famrel_family` FOREIGN KEY (`famrel_fam_ID`) REFERENCES `family_fam` (`fam_ID`) ON DELETE CASCADE,
  CONSTRAINT `fk_famrel_related_family` FOREIGN KEY (`famrel_related_fam_ID`) REFERENCES `family_fam` (`fam_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- END: family relationships table
