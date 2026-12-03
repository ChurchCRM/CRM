<?php

use ChurchCRM\dto\SystemURLs;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';
?>

<div class="container-fluid">
    <div class="card" id="importSources">
        <div class="list-group list-group-flush">
            <div class="list-group-item d-flex flex-wrap align-items-center gap-2">
                <i class="fa-solid fa-file-csv text-secondary" aria-hidden="true"></i>
                <div class="flex-grow-1">
                    <div class="fw-semibold"><?= gettext('Import from a Spreadsheet') ?></div>
                    <div class="text-secondary small"><?= gettext('Upload a CSV from Excel, Google Sheets, or your previous church management system and map columns to ChurchCRM fields.') ?></div>
                </div>
                <div class="btn-list">
                    <a href="<?= SystemURLs::getRootPath() ?>/admin/api/import/csv/families" class="btn btn-sm btn-outline-primary"><?= gettext('Download CSV Template') ?></a>
                    <a href="<?= SystemURLs::getRootPath() ?>/admin/import/csv" class="btn btn-sm btn-outline-primary"><?= gettext('Import CSV') ?></a>
                </div>
            </div>
            <div class="list-group-item d-flex flex-wrap align-items-center gap-2">
                <i class="fa-solid fa-file-invoice-dollar text-secondary" aria-hidden="true"></i>
                <div class="flex-grow-1">
                    <div class="fw-semibold"><?= gettext('Import Finance Records') ?></div>
                    <div class="text-secondary small"><?= gettext('Bring in pledges or giving history after your families are in ChurchCRM.') ?></div>
                </div>
                <div class="btn-list">
                    <a href="<?= SystemURLs::getRootPath() ?>/admin/import/finance" class="btn btn-sm btn-outline-primary"><?= gettext('Import Finance Records') ?></a>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
