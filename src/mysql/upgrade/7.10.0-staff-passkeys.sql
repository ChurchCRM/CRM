-- Staff and administrator passkeys. A separate table from member passkeys,
-- so a Member Portal credential cannot open a staff session. Deleting the
-- login removes its passkeys.

CREATE TABLE IF NOT EXISTS `user_passkey_upk` (
  `upk_ID`             int(11)               NOT NULL AUTO_INCREMENT,
  `upk_usr_ID`         mediumint(9) unsigned NOT NULL DEFAULT 0,
  `upk_CredentialId`   text                  NOT NULL DEFAULT (''),
  `upk_CredentialHash` char(64)              NOT NULL DEFAULT '',
  `upk_PublicKey`      text                  NOT NULL DEFAULT (''),
  `upk_SignCount`      bigint(20)            NOT NULL DEFAULT 0,
  `upk_UserHandle`     varchar(128)                   DEFAULT NULL,
  `upk_Transports`     varchar(255)                   DEFAULT NULL,
  `upk_Label`          varchar(255)                   DEFAULT NULL,
  `upk_CreatedAt`      datetime              NOT NULL DEFAULT '1970-01-01 00:00:00',
  `upk_LastUsedAt`     datetime                       DEFAULT NULL,
  PRIMARY KEY (`upk_ID`),
  UNIQUE KEY `upk_credential_uidx` (`upk_CredentialHash`),
  KEY `upk_user_idx`               (`upk_usr_ID`),
  CONSTRAINT `fk_upk_user` FOREIGN KEY (`upk_usr_ID`)
      REFERENCES `user_usr` (`usr_per_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
