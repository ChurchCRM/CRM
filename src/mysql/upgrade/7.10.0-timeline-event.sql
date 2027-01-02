-- Move system timeline audit rows out of note_nte into timeline_event (#13010).
-- Only known system/audit types move; user notes (type 'note', NULL, '', and legacy
-- pastoral note categories) stay in note_nte behind canReadNotes().

-- BEGIN: timeline_event table and audit migration
CREATE TABLE IF NOT EXISTS `timeline_event` (
  `tev_ID` int unsigned NOT NULL AUTO_INCREMENT,
  `tev_per_ID` mediumint(9) unsigned DEFAULT NULL,
  `tev_fam_ID` mediumint(9) unsigned DEFAULT NULL,
  `tev_Type` varchar(50) NOT NULL,
  `tev_Actor` mediumint(8) NOT NULL DEFAULT 0,
  `tev_Restricted` tinyint(1) unsigned NOT NULL DEFAULT 0,
  `tev_Text` text,
  `tev_Payload` text,
  `tev_OccurredAt` datetime NOT NULL,
  PRIMARY KEY (`tev_ID`),
  KEY `tev_person_time_idx` (`tev_per_ID`, `tev_OccurredAt`),
  KEY `tev_family_time_idx` (`tev_fam_ID`, `tev_OccurredAt`),
  KEY `tev_actor_idx` (`tev_Actor`),
  KEY `tev_type_time_idx` (`tev_Type`, `tev_OccurredAt`),
  CONSTRAINT `fk_tev_person` FOREIGN KEY (`tev_per_ID`) REFERENCES `person_per` (`per_ID`) ON DELETE RESTRICT,
  CONSTRAINT `fk_tev_family` FOREIGN KEY (`tev_fam_ID`) REFERENCES `family_fam` (`fam_ID`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

START TRANSACTION;

INSERT INTO `timeline_event` (
  `tev_per_ID`,
  `tev_fam_ID`,
  `tev_Type`,
  `tev_Actor`,
  `tev_Restricted`,
  `tev_Text`,
  `tev_Payload`,
  `tev_OccurredAt`
)
SELECT
  NULLIF(`nte_per_ID`, 0),
  NULLIF(`nte_fam_ID`, 0),
  `nte_Type`,
  `nte_EnteredBy`,
  CASE WHEN `nte_Private` <> 0 THEN 1 ELSE 0 END,
  `nte_Text`,
  NULL,
  COALESCE(`nte_DateLastEdited`, `nte_DateEntered`)
FROM `note_nte`
WHERE `nte_Type` IN (
  'create',
  'edit',
  'directory',
  'photo',
  'group',
  'verify',
  'verify-link',
  'verify-URL',
  'user',
  'login',
  'delete-note',
  'grade',
  'merge'
)
ORDER BY `nte_ID`;

DELETE FROM `note_nte`
WHERE `nte_Type` IN (
  'create',
  'edit',
  'directory',
  'photo',
  'group',
  'verify',
  'verify-link',
  'verify-URL',
  'user',
  'login',
  'delete-note',
  'grade',
  'merge'
);

COMMIT;
-- END: timeline_event table and audit migration
