INSERT IGNORE INTO `role_rol` (`rol_Key`, `rol_Name`, `rol_Kind`)
VALUES ('places-manager', 'Manage places', 'builtin');

INSERT IGNORE INTO `role_grant_rgr` (`rgr_rol_ID`, `rgr_Permission`, `rgr_Scope`)
SELECT `rol_ID`, 'places.manage', 'all'
FROM `role_rol` WHERE `rol_Key` = 'places-manager' AND `rol_Kind` = 'builtin';
