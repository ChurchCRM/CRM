CREATE TABLE IF NOT EXISTS `finance_import_receipt_fir` (
  `fir_id` varchar(32) NOT NULL,
  `fir_user_id` mediumint(9) unsigned NOT NULL,
  `fir_created_at` datetime NOT NULL,
  `fir_summary` mediumtext NOT NULL,
  PRIMARY KEY (`fir_id`),
  KEY `idx_fir_user_created` (`fir_user_id`, `fir_created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
