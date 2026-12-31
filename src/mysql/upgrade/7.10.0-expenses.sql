CREATE TABLE IF NOT EXISTS `expense_category_ecat` (
  `ecat_ID` int unsigned NOT NULL AUTO_INCREMENT,
  `ecat_Name` varchar(50) NOT NULL,
  `ecat_Active` tinyint(1) NOT NULL DEFAULT 1,
  `ecat_Order` int NOT NULL DEFAULT 0,
  `ecat_fun_ID` tinyint(3) DEFAULT NULL,
  PRIMARY KEY (`ecat_ID`),
  UNIQUE KEY `expense_category_name_uidx` (`ecat_Name`),
  KEY `expense_category_fund_idx` (`ecat_fun_ID`),
  CONSTRAINT `fk_expense_category_fund` FOREIGN KEY (`ecat_fun_ID`) REFERENCES `donationfund_fun` (`fun_ID`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `expense_exp` (
  `exp_ID` int unsigned NOT NULL AUTO_INCREMENT,
  `exp_Status` varchar(20) NOT NULL DEFAULT 'paid',
  `exp_Date` date NOT NULL,
  `exp_Payee` varchar(100) NOT NULL,
  `exp_ecat_ID` int unsigned NOT NULL,
  `exp_fun_ID` tinyint(3) DEFAULT NULL,
  `exp_Amount` decimal(10,2) NOT NULL,
  `exp_Description` varchar(255) NOT NULL DEFAULT '',
  `exp_Method` varchar(20) DEFAULT NULL,
  `exp_Reference` varchar(100) DEFAULT NULL,
  `exp_PaidDate` date DEFAULT NULL,
  `exp_Version` int unsigned NOT NULL DEFAULT 1,
  `exp_CreatedDate` datetime NOT NULL,
  `exp_EnteredBy` mediumint(9) unsigned NOT NULL,
  PRIMARY KEY (`exp_ID`),
  KEY `expense_status_idx` (`exp_Status`),
  KEY `expense_date_idx` (`exp_Date`),
  KEY `expense_category_idx` (`exp_ecat_ID`),
  KEY `expense_fund_idx` (`exp_fun_ID`),
  CONSTRAINT `fk_expense_category` FOREIGN KEY (`exp_ecat_ID`) REFERENCES `expense_category_ecat` (`ecat_ID`) ON DELETE RESTRICT,
  CONSTRAINT `fk_expense_fund` FOREIGN KEY (`exp_fun_ID`) REFERENCES `donationfund_fun` (`fun_ID`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `expense_category_ecat` (`ecat_Name`, `ecat_Order`) VALUES
  ('Ministry Supplies', 1),
  ('Food and Hospitality', 2),
  ('Building and Utilities', 3),
  ('Office', 4),
  ('Events', 5),
  ('Missions and Outreach', 6),
  ('Other', 7);
