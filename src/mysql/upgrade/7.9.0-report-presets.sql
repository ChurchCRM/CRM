CREATE TABLE IF NOT EXISTS `report_preset_rpp` (
  `rpp_ID` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `rpp_per_ID` mediumint(9) unsigned NOT NULL,
  `rpp_report` varchar(64) NOT NULL,
  `rpp_name` varchar(100) NOT NULL,
  `rpp_options` mediumtext NOT NULL,
  PRIMARY KEY (`rpp_ID`),
  UNIQUE KEY `uq_rpp_user_report_name` (`rpp_per_ID`, `rpp_report`, `rpp_name`),
  CONSTRAINT `fk_report_preset_user` FOREIGN KEY (`rpp_per_ID`) REFERENCES `user_usr` (`usr_per_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
