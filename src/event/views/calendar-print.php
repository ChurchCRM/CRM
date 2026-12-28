<?php

use ChurchCRM\Bootstrapper;
use ChurchCRM\dto\ChurchMetaData;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InputUtils;

// A bare page with no app chrome and no theme switcher: it is a preview of white paper.
require_once SystemURLs::getDocumentRoot() . '/Include/Header-Security.php';

$localeInfo = Bootstrapper::getCurrentLocale();
?>
<!DOCTYPE html>
<html<?= $localeInfo->isRTL() ? ' dir="rtl"' : '' ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php require SystemURLs::getDocumentRoot() . '/Include/partials/head-assets.php'; ?>
    <link rel="stylesheet" href="<?= SystemURLs::assetVersioned('/skin/v2/calendar-print.min.css') ?>">
    <link rel="stylesheet" href="<?= SystemURLs::assetVersioned($calendarTheme['themeCss']) ?>">
    <link rel="stylesheet" href="<?= SystemURLs::assetVersioned($calendarTheme['paletteCss']) ?>">
</head>
<body class="bg-white">
    <script nonce="<?= SystemURLs::getCSPNonce() ?>">
        window.CRM.applyPageConfig(<?= InputUtils::jsonEncodeForScript([
            'root'         => SystemURLs::getRootPath(),
            'lang'         => $localeInfo->getLanguageCode(),
            'shortLocale'  => $localeInfo->getShortLocale(),
            'localeConfig' => $localeInfo->getLocaleConfigArray(),
        ]) ?>);
        window.CRM.calendarPrintArgs = <?= InputUtils::jsonEncodeForScript($printArgs) ?>;
    </script>

    <main class="container-fluid py-3 calendar-print-sheet" id="calendarPrintSheet">
        <div class="d-print-none d-flex flex-wrap justify-content-between gap-2 mb-3">
            <a class="btn btn-outline-secondary" id="calendarPrintBack" href="<?= SystemURLs::getRootPath() ?>/event/calendars">
                <i class="fa-solid fa-arrow-left me-1"></i><?= gettext('Calendar') ?>
            </a>
            <div class="btn-list">
                <div class="btn-group" role="group" aria-label="<?= InputUtils::escapeAttribute(gettext('Layout')) ?>">
                    <a class="btn <?= $view === 'grid' ? 'btn-primary' : 'btn-outline-secondary' ?>" id="calendarPrintGridView" href="<?= InputUtils::escapeAttribute($gridViewUrl) ?>"<?= $view === 'grid' ? ' aria-current="page"' : '' ?>>
                        <?= gettext('Grid') ?>
                    </a>
                    <a class="btn <?= $view === 'list' ? 'btn-primary' : 'btn-outline-secondary' ?>" id="calendarPrintListView" href="<?= InputUtils::escapeAttribute($listViewUrl) ?>"<?= $view === 'list' ? ' aria-current="page"' : '' ?>>
                        <?= gettext('List') ?>
                    </a>
                </div>
                <a class="btn btn-outline-secondary" id="calendarPrintPrevious" href="<?= InputUtils::escapeAttribute($previousMonthUrl) ?>">
                    <i class="fa-solid fa-chevron-left me-1"></i><?= gettext('Previous') ?>
                </a>
                <a class="btn btn-outline-secondary" id="calendarPrintNext" href="<?= InputUtils::escapeAttribute($nextMonthUrl) ?>">
                    <?= gettext('Next') ?><i class="fa-solid fa-chevron-right ms-1"></i>
                </a>
                <button type="button" class="btn btn-primary" id="calendarPrintButton" disabled>
                    <i class="fa-solid fa-print me-1"></i><?= gettext('Print') ?>
                </button>
            </div>
        </div>
        <div class="alert alert-danger d-none" id="calendarPrintError" role="alert">
            <?= gettext('Some events could not be loaded. Reload the page before printing.') ?>
        </div>
        <header class="text-center mb-2">
            <div class="text-secondary"><?= InputUtils::escapeHTML(ChurchMetaData::getChurchName()) ?></div>
            <h1 class="mb-0" id="calendarPrintTitle"></h1>
        </header>
        <div class="calendar-print-scroll">
            <div class="calendar-print-grid<?= $view === 'list' ? ' calendar-print-list' : '' ?>" id="calendarPrintGrid"></div>
        </div>
    </main>

    <script src="<?= SystemURLs::assetVersioned('/skin/v2/calendar-print.min.js') ?>"></script>
</body>
</html>
