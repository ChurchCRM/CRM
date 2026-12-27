<?php

use ChurchCRM\dto\SystemURLs;
use Propel\Runtime\Propel;

// An administrator who already answered the sharing question is not asked again.
Propel::getConnection()->exec("INSERT IGNORE INTO config_cfg (cfg_name, cfg_value)
    SELECT 'sTelemetryLevel', 'default' FROM config_cfg WHERE cfg_name = 'sTelemetryAskedVersion' AND cfg_value <> ''");

// No release reads this file any more; left in place it would be listed as an orphaned file.
@unlink(SystemURLs::getDocumentRoot() . '/Include/TelemetryMilestones.php');
