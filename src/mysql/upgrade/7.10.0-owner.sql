-- A church with one login, an administrator, gets its Owner without being asked.
UPDATE `user_usr`
SET `usr_IsOwner` = 1
WHERE `usr_Admin` = 1
  AND (SELECT COUNT(*) FROM (SELECT `usr_per_ID` FROM `user_usr`) AS `logins`) = 1;

-- The Owner needs no old permission, so that church starts on roles only, like a new one.
INSERT INTO `config_cfg` (`cfg_name`, `cfg_value`)
SELECT 'sAuthorizationMode', 'roles-only' FROM `user_usr` HAVING COUNT(*) = 1 AND MAX(`usr_IsOwner`) = 1
ON DUPLICATE KEY UPDATE `cfg_value` = 'roles-only';
