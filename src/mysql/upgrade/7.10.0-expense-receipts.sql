CREATE TABLE IF NOT EXISTS `expense_receipt_ercp` (
  `ercp_ID` int unsigned NOT NULL AUTO_INCREMENT,
  `ercp_exp_ID` int unsigned NOT NULL,
  `ercp_Name` varchar(180) NOT NULL,
  `ercp_Type` varchar(50) NOT NULL,
  `ercp_Size` int NOT NULL,
  `ercp_Content` mediumblob NOT NULL,
  PRIMARY KEY (`ercp_ID`),
  KEY `expense_receipt_expense_idx` (`ercp_exp_ID`),
  CONSTRAINT `fk_expense_receipt` FOREIGN KEY (`ercp_exp_ID`) REFERENCES `expense_exp` (`exp_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
