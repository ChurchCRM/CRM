-- A church with one login, an administrator, gets its Owner without being asked.
UPDATE `user_usr`
SET `usr_IsOwner` = 1
WHERE `usr_Admin` = 1
  AND (SELECT COUNT(*) FROM (SELECT `usr_per_ID` FROM `user_usr`) AS `logins`) = 1;
