<?php

use ChurchCRM\dto\SystemURLs;

// This page renders before the kiosk app (and any routing) exists, so pin the
// route instead of letting PageTelemetry fall back to the server-derived path.
$_telemetryRoute = '/kiosk/registration-closed';
require_once __DIR__ . '/../../Include/PageTelemetry.php';
require_once __DIR__ . '/../../Include/Header-Security.php';

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= gettext('Kiosk Registration Disabled') ?></title>
    <link rel="stylesheet" href="<?= SystemURLs::assetVersioned('/skin/v2/kiosk-registration-closed.min.css') ?>">
</head>
<body class="kiosk-registration-closed">
    <div class="kiosk-message-container">
        <div class="kiosk-message-icon">🔒</div>
        <h1 class="kiosk-message-title"><?= gettext('Kiosk Registration Disabled') ?></h1>
        <p class="kiosk-message-text"><?= gettext('New kiosk device registration is currently disabled. Please contact your system administrator to enable kiosk registration.') ?></p>
        <a href="" class="kiosk-retry-btn"><?= gettext('Try Again') ?></a>
    </div>
</body>
</html>
