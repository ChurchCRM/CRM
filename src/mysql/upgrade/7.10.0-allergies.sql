START TRANSACTION;

SET @allergies_unset = NOT EXISTS (
    SELECT 1 FROM `config_cfg`
    WHERE `cfg_name` = 'iAllergiesPropertyId' AND COALESCE(`cfg_value`, '') <> ''
);
SET @allergies_id = (
    SELECT MIN(`pro_ID`) FROM `property_pro`
    WHERE `pro_Class` = 'p' AND `pro_Name` = 'Allergies'
);

INSERT INTO `propertytype_prt` (`prt_Class`, `prt_Name`, `prt_Description`)
SELECT 'p', 'General', 'General Person Properties'
WHERE @allergies_unset AND @allergies_id IS NULL
  AND NOT EXISTS (
      SELECT 1 FROM `propertytype_prt` WHERE `prt_Class` = 'p' AND `prt_Name` = 'General'
  );

INSERT INTO `property_pro` (`pro_Class`, `pro_prt_ID`, `pro_Name`, `pro_Description`, `pro_Prompt`)
SELECT 'p', `prt_ID`, 'Allergies', 'has allergies.', 'Which allergies?'
FROM `propertytype_prt`
WHERE @allergies_unset AND @allergies_id IS NULL
  AND `prt_Class` = 'p' AND `prt_Name` = 'General'
ORDER BY `prt_ID`
LIMIT 1;

SET @allergies_id = (
    SELECT MIN(`pro_ID`) FROM `property_pro`
    WHERE `pro_Class` = 'p' AND `pro_Name` = 'Allergies'
);

INSERT INTO `config_cfg` (`cfg_name`, `cfg_value`)
SELECT 'iAllergiesPropertyId', CAST(@allergies_id AS CHAR)
WHERE @allergies_unset AND @allergies_id IS NOT NULL
ON DUPLICATE KEY UPDATE `cfg_value` = COALESCE(NULLIF(`cfg_value`, ''), CAST(@allergies_id AS CHAR));

COMMIT;
