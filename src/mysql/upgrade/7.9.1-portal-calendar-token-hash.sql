-- BEGIN: portal calendar feed tokens stored as hashes
-- The sign-in row keeps "sha256:" plus the SHA-256 of each member's feed
-- token, so the addresses members already use keep working and a database
-- copy holds no working feed link. The prefix marks a converted row, so
-- running this file again leaves converted rows as they are. The plain
-- copies the 7.8.3 cutover left in user_usr are no longer read, so they are
-- cleared.
ALTER TABLE `person_signin_psi` MODIFY `psi_CalendarToken` varchar(71) DEFAULT NULL;

UPDATE `person_signin_psi`
SET `psi_CalendarToken` = CONCAT('sha256:', SHA2(`psi_CalendarToken`, 256))
WHERE `psi_CalendarToken` IS NOT NULL
  AND `psi_CalendarToken` NOT LIKE 'sha256:%';

UPDATE `user_usr`
SET `usr_PortalCalendarToken` = NULL
WHERE `usr_PortalCalendarToken` IS NOT NULL;
-- END: portal calendar feed tokens stored as hashes
