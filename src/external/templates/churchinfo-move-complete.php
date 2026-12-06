<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Bootstrapper;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header-Security.php';
$locale = Bootstrapper::getCurrentLocale();
$title = gettext('Your ChurchInfo data is ready');
$rows = [
    'families' => gettext('Families'),
    'people' => gettext('People'),
    'givingRecords' => gettext('Giving records'),
];
?>
<!doctype html>
<html lang="<?= InputUtils::escapeAttribute(str_replace('_', '-', $locale->getLocale())) ?>" dir="<?= $locale->isRTL() ? 'rtl' : 'ltr' ?>" data-theme-mode="auto">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= InputUtils::escapeHTML($title) ?></title>
    <script src="<?= SystemURLs::assetVersioned('/skin/v2/theme.min.js') ?>"></script>
    <link rel="stylesheet" href="<?= SystemURLs::assetVersioned($locale->isRTL() ? '/skin/v2/churchcrm-rtl.min.css' : '/skin/v2/churchcrm.min.css') ?>">
</head>
<body class="page-auth">
<main class="container py-5">
    <div class="card">
        <div class="card-body">
            <h1><?= InputUtils::escapeHTML($title) ?></h1>
            <dl class="row" id="churchInfoMoveCounts">
                <?php foreach ($rows as $key => $label): ?>
                    <dt class="col-8"><?= InputUtils::escapeHTML($label) ?></dt>
                    <dd class="col-4" data-count="<?= InputUtils::escapeAttribute($key) ?>"><?= $counts[$key] ?></dd>
                <?php endforeach; ?>
            </dl>
            <p><?= gettext('Sign in with a user name and password from the old system.') ?></p>
            <a href="<?= InputUtils::escapeAttribute(AuthenticationManager::getStaffSignInURL()) ?>" class="btn btn-primary" id="churchInfoMoveSignIn"><?= gettext('Sign in') ?></a>
        </div>
    </div>
</main>
</body>
</html>
