CREATE TABLE IF NOT EXISTS `address_suggestion_asg` (
  `asg_ID`                int(10) unsigned      NOT NULL AUTO_INCREMENT,
  `asg_fam_ID`            mediumint(9) unsigned DEFAULT NULL,
  `asg_per_ID`            mediumint(9) unsigned DEFAULT NULL,
  `asg_Provider`          varchar(50)           NOT NULL,
  `asg_Address1`          varchar(255)          DEFAULT NULL,
  `asg_City`              varchar(50)           DEFAULT NULL,
  `asg_State`             varchar(50)           DEFAULT NULL,
  `asg_Zip`               varchar(50)           DEFAULT NULL,
  `asg_Country`           varchar(50)           DEFAULT NULL,
  `asg_Status`            varchar(20)           NOT NULL,
  `asg_AddressHash`       char(40)              NOT NULL,
  `asg_DateCreated`       datetime              NOT NULL,
  `asg_DateResolved`      datetime              DEFAULT NULL,
  `asg_ResolvedBy_per_ID` mediumint(9) unsigned DEFAULT NULL,
  PRIMARY KEY (`asg_ID`),
  KEY `idx_asg_fam_ID` (`asg_fam_ID`),
  KEY `idx_asg_per_ID` (`asg_per_ID`),
  KEY `idx_asg_Status` (`asg_Status`),
  CONSTRAINT `fk_asg_family` FOREIGN KEY (`asg_fam_ID`)
      REFERENCES `family_fam` (`fam_ID`) ON DELETE CASCADE,
  CONSTRAINT `fk_asg_person` FOREIGN KEY (`asg_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
