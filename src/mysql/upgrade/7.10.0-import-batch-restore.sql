CREATE TABLE IF NOT EXISTS `import_batch_restore` (
  `ibr_batch_id` int(10) unsigned NOT NULL,
  `ibr_person_id` mediumint(9) unsigned NOT NULL,
  `ibr_snapshot` longtext NOT NULL,
  PRIMARY KEY (`ibr_batch_id`, `ibr_person_id`),
  CONSTRAINT `fk_import_batch_restore_batch` FOREIGN KEY (`ibr_batch_id`) REFERENCES `import_batch` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
