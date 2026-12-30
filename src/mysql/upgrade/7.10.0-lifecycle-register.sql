-- Church register: baptisms, marriages, funerals and other milestones as
-- register entries on a person. Two new tables and the built-in types; no
-- existing column changes. Safe to run again: every statement is guarded.

CREATE TABLE IF NOT EXISTS `lifecycle_type_lct` (
  `lct_ID`     int(11)              NOT NULL AUTO_INCREMENT,
  `lct_Key`    varchar(50)          NOT NULL,
  `lct_Name`   varchar(100)                  DEFAULT NULL,
  `lct_Kind`   varchar(10)          NOT NULL,
  `lct_Active` tinyint(1) unsigned  NOT NULL DEFAULT 1,
  `lct_Order`  smallint(5)          NOT NULL DEFAULT 0,
  PRIMARY KEY (`lct_ID`),
  UNIQUE KEY `lct_key_uidx` (`lct_Key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `lifecycle_record_lcr` (
  `lcr_ID`               int(11)               NOT NULL AUTO_INCREMENT,
  `lcr_lct_ID`           int(11)               NOT NULL,
  `lcr_per_ID`           mediumint(9) unsigned NOT NULL,
  `lcr_Date`             date                  NOT NULL,
  `lcr_partner_per_ID`   mediumint(9) unsigned          DEFAULT NULL,
  `lcr_PartnerName`      varchar(150)                   DEFAULT NULL,
  `lcr_officiant_per_ID` mediumint(9) unsigned          DEFAULT NULL,
  `lcr_OfficiantName`    varchar(150)                   DEFAULT NULL,
  `lcr_Witnesses`        varchar(500)                   DEFAULT NULL,
  `lcr_Place`            varchar(255)                   DEFAULT NULL,
  `lcr_Volume`           varchar(20)                    DEFAULT NULL,
  `lcr_Page`             varchar(20)                    DEFAULT NULL,
  `lcr_Entry`            varchar(20)                    DEFAULT NULL,
  `lcr_Remarks`          varchar(1000)                  DEFAULT NULL,
  `lcr_DateEntered`      datetime              NOT NULL,
  `lcr_EnteredBy`        mediumint(9) unsigned          DEFAULT NULL,
  `lcr_DateLastEdited`   datetime                       DEFAULT NULL,
  `lcr_EditedBy`         mediumint(9) unsigned          DEFAULT NULL,
  `lcr_CreateToken`      varchar(36)                    DEFAULT NULL,
  PRIMARY KEY (`lcr_ID`),
  UNIQUE KEY `lcr_create_token_uidx` (`lcr_CreateToken`),
  KEY `lcr_person_idx` (`lcr_per_ID`),
  KEY `lcr_partner_idx` (`lcr_partner_per_ID`),
  KEY `lcr_officiant_idx` (`lcr_officiant_per_ID`),
  KEY `lcr_type_date_idx` (`lcr_lct_ID`, `lcr_Date`),
  KEY `lcr_date_idx` (`lcr_Date`),
  CONSTRAINT `fk_lcr_type` FOREIGN KEY (`lcr_lct_ID`)
      REFERENCES `lifecycle_type_lct` (`lct_ID`) ON DELETE RESTRICT,
  CONSTRAINT `fk_lcr_person` FOREIGN KEY (`lcr_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE RESTRICT,
  CONSTRAINT `fk_lcr_partner` FOREIGN KEY (`lcr_partner_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE RESTRICT,
  CONSTRAINT `fk_lcr_officiant` FOREIGN KEY (`lcr_officiant_per_ID`)
      REFERENCES `person_per` (`per_ID`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `lifecycle_type_lct` (`lct_Key`, `lct_Kind`, `lct_Active`, `lct_Order`) VALUES
  ('baptism', 'general', 1, 0),
  ('dedication', 'general', 1, 1),
  ('confirmation', 'general', 1, 2),
  ('marriage', 'marriage', 1, 3),
  ('ordination', 'general', 1, 4),
  ('funeral', 'funeral', 1, 5);
