START TRANSACTION;

SET @do_not_email_unset = NOT EXISTS (
    SELECT 1 FROM `config_cfg`
    WHERE `cfg_name` = 'iDoNotEmailPropertyId' AND COALESCE(`cfg_value`, '') <> ''
);
SET @do_not_email_id = (
    SELECT MIN(`pro_ID`) FROM `property_pro`
    WHERE `pro_Class` = 'p' AND `pro_Name` = 'Do Not Email'
);

INSERT INTO `propertytype_prt` (`prt_Class`, `prt_Name`, `prt_Description`)
SELECT 'p', 'General', 'General Person Properties'
WHERE @do_not_email_unset AND @do_not_email_id IS NULL
  AND NOT EXISTS (
      SELECT 1 FROM `propertytype_prt` WHERE `prt_Class` = 'p' AND `prt_Name` = 'General'
  );

INSERT INTO `property_pro` (`pro_Class`, `pro_prt_ID`, `pro_Name`, `pro_Description`, `pro_Prompt`)
SELECT 'p', `prt_ID`, 'Do Not Email', 'does not receive email.', ''
FROM `propertytype_prt`
WHERE @do_not_email_unset AND @do_not_email_id IS NULL
  AND `prt_Class` = 'p' AND `prt_Name` = 'General'
ORDER BY `prt_ID`
LIMIT 1;

SET @do_not_email_id = (
    SELECT MIN(`pro_ID`) FROM `property_pro`
    WHERE `pro_Class` = 'p' AND `pro_Name` = 'Do Not Email'
);

INSERT INTO `config_cfg` (`cfg_name`, `cfg_value`)
SELECT 'iDoNotEmailPropertyId', CAST(@do_not_email_id AS CHAR)
WHERE @do_not_email_unset AND @do_not_email_id IS NOT NULL
ON DUPLICATE KEY UPDATE `cfg_value` = COALESCE(NULLIF(`cfg_value`, ''), CAST(@do_not_email_id AS CHAR));

COMMIT;
