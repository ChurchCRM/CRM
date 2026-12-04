-- Sunday School attendance-sheet dates are per-user preferences, so they live in
-- user_settings like every other preference (#9088). The 4.3.0 settings migration
-- copied usr_CalStart and usr_CalEnd to ui.search.calendar.* but the app kept
-- reading the user_usr columns, so those copies were never read. This finishes that
-- move: the ten usr_Cal* columns become sundayschool.attendance.* settings and the
-- unread copies are deleted. Statements that name the columns run only while they
-- are still there, so resetting this file's checkpoint and running it again is safe.
-- BEGIN: move usr_Cal* columns to user_settings

SET @ss_has_cols = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_usr'
      AND COLUMN_NAME IN ('usr_CalStart', 'usr_CalEnd', 'usr_CalNoSchool1', 'usr_CalNoSchool2', 'usr_CalNoSchool3',
                          'usr_CalNoSchool4', 'usr_CalNoSchool5', 'usr_CalNoSchool6', 'usr_CalNoSchool7', 'usr_CalNoSchool8')
);

-- The legacy columns hold the live values when a destination key already exists.
SET @_sql = IF(
    @ss_has_cols = 10,
    'REPLACE INTO `user_settings` (`user_id`, `setting_name`, `setting_value`)
     SELECT `usr_per_ID`, ''sundayschool.attendance.firstSunday'', DATE_FORMAT(`usr_CalStart`, ''%Y-%m-%d'') FROM `user_usr` WHERE YEAR(`usr_CalStart`) > 0
     UNION ALL SELECT `usr_per_ID`, ''sundayschool.attendance.lastSunday'', DATE_FORMAT(`usr_CalEnd`, ''%Y-%m-%d'') FROM `user_usr` WHERE YEAR(`usr_CalEnd`) > 0
     UNION ALL SELECT `usr_per_ID`, ''sundayschool.attendance.noSchool1'', DATE_FORMAT(`usr_CalNoSchool1`, ''%Y-%m-%d'') FROM `user_usr` WHERE YEAR(`usr_CalNoSchool1`) > 0
     UNION ALL SELECT `usr_per_ID`, ''sundayschool.attendance.noSchool2'', DATE_FORMAT(`usr_CalNoSchool2`, ''%Y-%m-%d'') FROM `user_usr` WHERE YEAR(`usr_CalNoSchool2`) > 0
     UNION ALL SELECT `usr_per_ID`, ''sundayschool.attendance.noSchool3'', DATE_FORMAT(`usr_CalNoSchool3`, ''%Y-%m-%d'') FROM `user_usr` WHERE YEAR(`usr_CalNoSchool3`) > 0
     UNION ALL SELECT `usr_per_ID`, ''sundayschool.attendance.noSchool4'', DATE_FORMAT(`usr_CalNoSchool4`, ''%Y-%m-%d'') FROM `user_usr` WHERE YEAR(`usr_CalNoSchool4`) > 0
     UNION ALL SELECT `usr_per_ID`, ''sundayschool.attendance.noSchool5'', DATE_FORMAT(`usr_CalNoSchool5`, ''%Y-%m-%d'') FROM `user_usr` WHERE YEAR(`usr_CalNoSchool5`) > 0
     UNION ALL SELECT `usr_per_ID`, ''sundayschool.attendance.noSchool6'', DATE_FORMAT(`usr_CalNoSchool6`, ''%Y-%m-%d'') FROM `user_usr` WHERE YEAR(`usr_CalNoSchool6`) > 0
     UNION ALL SELECT `usr_per_ID`, ''sundayschool.attendance.noSchool7'', DATE_FORMAT(`usr_CalNoSchool7`, ''%Y-%m-%d'') FROM `user_usr` WHERE YEAR(`usr_CalNoSchool7`) > 0
     UNION ALL SELECT `usr_per_ID`, ''sundayschool.attendance.noSchool8'', DATE_FORMAT(`usr_CalNoSchool8`, ''%Y-%m-%d'') FROM `user_usr` WHERE YEAR(`usr_CalNoSchool8`) > 0',
    'DO 0'
);
PREPARE _ss FROM @_sql;
EXECUTE _ss;
DEALLOCATE PREPARE _ss;

SET @_sql = IF(
    @ss_has_cols = 10,
    'ALTER TABLE `user_usr`
       DROP COLUMN `usr_CalStart`, DROP COLUMN `usr_CalEnd`,
       DROP COLUMN `usr_CalNoSchool1`, DROP COLUMN `usr_CalNoSchool2`, DROP COLUMN `usr_CalNoSchool3`, DROP COLUMN `usr_CalNoSchool4`,
       DROP COLUMN `usr_CalNoSchool5`, DROP COLUMN `usr_CalNoSchool6`, DROP COLUMN `usr_CalNoSchool7`, DROP COLUMN `usr_CalNoSchool8`',
    'DO 0'
);
PREPARE _ss FROM @_sql;
EXECUTE _ss;
DEALLOCATE PREPARE _ss;

DELETE FROM `user_settings` WHERE `setting_name` IN ('ui.search.calendar.start', 'ui.search.calendar.end');

-- END: move usr_Cal* columns to user_settings
