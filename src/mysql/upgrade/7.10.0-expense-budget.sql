CREATE TABLE IF NOT EXISTS `expense_budget_ebud` (
  `ebud_ecat_ID` int unsigned NOT NULL,
  `ebud_FYID` int NOT NULL,
  `ebud_Amount` decimal(10,2) NOT NULL,
  PRIMARY KEY (`ebud_ecat_ID`, `ebud_FYID`),
  CONSTRAINT `fk_expense_budget_category` FOREIGN KEY (`ebud_ecat_ID`) REFERENCES `expense_category_ecat` (`ecat_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
