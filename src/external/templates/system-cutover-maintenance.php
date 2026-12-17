<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header-Security.php';

$root = $sRootPath ?? SystemURLs::getRootPath();
$actor = !empty($actor);
$signedIn = !empty($signedIn);
$backupReady = !empty($backupReady);
$downloadName = isset($downloadName) && is_string($downloadName) ? $downloadName : '';
$errorMessage = isset($errorMessage) && is_string($errorMessage) ? $errorMessage : '';
?>
<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= gettext('Database Upgrade') ?></title>
    <link rel="stylesheet" href="<?= SystemURLs::assetVersioned('/skin/v2/churchcrm.min.css') ?>">
</head>
<body class="page-auth">
<main class="container py-5">
    <div class="card"><div class="card-body" id="cutover-maintenance">
        <h1><?= gettext('Database Upgrade') ?></h1>
        <p><?= gettext('An administrator has to finish this upgrade before anyone can continue.') ?></p>
        <?php if ($errorMessage !== '') { ?>
            <p id="cutover-error" class="alert alert-danger" role="alert"><?= InputUtils::escapeHTML($errorMessage) ?></p>
        <?php } ?>
        <?php if (!$signedIn) { ?>
            <p><?= gettext('Sign in as an administrator. The upgrade takes a backup and then updates permissions. You become the Owner.') ?></p>
            <a id="cutover-sign-in" class="btn btn-primary" href="<?= InputUtils::escapeAttribute($root . '/session/begin') ?>"><?= gettext('Sign In') ?></a>
        <?php } elseif (!$actor) { ?>
            <p id="cutover-waiting"><?= gettext('You are signed in. An administrator still has to finish this upgrade.') ?></p>
        <?php } else { ?>
            <div id="cutover-wizard">
                <?php if (!$backupReady) { ?>
                    <p><?= gettext('Create a backup before the upgrade continues. ChurchCRM keeps the file for you to download.') ?></p>
                    <form method="post" action="<?= InputUtils::escapeAttribute($root . '/external/system/db-upgrade/backup') ?>">
                        <?= CSRFUtils::getTokenInputField() ?>
                        <button type="submit" id="cutover-backup" class="btn btn-primary"><?= gettext('Create Backup') ?></button>
                    </form>
                <?php } else { ?>
                    <p id="cutover-backup-done"><?= gettext('Backup Complete') ?></p>
                    <p><?= gettext('The backup is saved. Finish the upgrade to update permissions. You will be the Owner.') ?></p>
                    <?php if ($downloadName !== '') { ?>
                        <p><a id="cutover-download" href="<?= InputUtils::escapeAttribute($root . '/external/system/db-upgrade/download/' . rawurlencode($downloadName)) ?>"><?= gettext('Download Backup') ?></a></p>
                    <?php } ?>
                    <form method="post" action="<?= InputUtils::escapeAttribute($root . '/external/system/db-upgrade/finish') ?>">
                        <?= CSRFUtils::getTokenInputField() ?>
                        <button type="submit" id="cutover-finish" class="btn btn-primary"><?= gettext('Finish Upgrade') ?></button>
                    </form>
                <?php } ?>
            </div>
        <?php } ?>
    </div></div>
</main>
</body>
</html>
