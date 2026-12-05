<?php

use ChurchCRM\Service\PhotoGuidMigrationService;

// Rename every Person and Family photo from Images/{Type}/{id}.ext to its record's
// {guid}.ext (#12156). Runs after 7.9.0-person-family-guids.php gives every record a GUID.
// Copy, verify, then delete, so a failure leaves a photo on its legacy name, where the
// legacy fallback still serves it. A photo that cannot be renamed is logged, not fatal.
PhotoGuidMigrationService::run($connection);
