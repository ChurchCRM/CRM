<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\ImportSourceProfiles;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$root = SystemURLs::getRootPath();
?>

<div class="container-fluid" id="importSources">
    <?php if (AuthenticationManager::getCurrentUser()->isBackupRestoreEnabled()): ?>
    <div class="card mb-3" id="importBackup">
        <div class="card-header">
            <h3 class="card-title"><i class="fa-solid fa-database me-2" aria-hidden="true"></i><?= gettext('From ChurchInfo or another ChurchCRM server') ?></h3>
        </div>
        <div class="card-body">
            <p><?= gettext('Moving your whole database? Do this first: it replaces everything on this install, including user accounts.') ?></p>
            <ol>
                <li><?= gettext('On the old system, create a database backup and download it.') ?></li>
                <li><?= gettext('Upload the file here. Supported formats') ?>: .sql, .sql.gz, .tar.gz</li>
                <li><?= gettext('The data is upgraded to this version automatically.') ?></li>
                <li><?= gettext('Sign in with a user name and password from the old system.') ?></li>
            </ol>
            <div class="btn-list">
                <a href="<?= $root ?>/admin/system/restore" class="btn btn-primary"><?= gettext('Restore a Backup') ?></a>
                <a href="<?= InputUtils::escapeAttribute(SystemURLs::attributed('https://docs.churchcrm.io/administration/backup-restore', 'import_page')) ?>" class="btn btn-link" target="_blank" rel="noopener noreferrer"><?= gettext('Backup and restore guide') ?></a>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <section class="card mb-3" aria-labelledby="importPlan">
        <div class="card-header">
            <h3 class="card-title" id="importPlan"><?= gettext('Plan your CSV imports') ?></h3>
        </div>
        <div class="card-body">
            <ol>
                <li><a href="#importSpreadsheet"><?= gettext('Import People') ?></a></li>
                <li><a href="#importRosters"><?= gettext('Import Group Rosters') ?></a></li>
                <li><a href="#importFinance"><?= gettext('Import Finance Records') ?></a></li>
            </ol>
            <p><?= gettext('Keep a separate copy of your attendance history. This screen cannot import it.') ?></p>
            <?php
            $importSource = ImportSourceProfiles::GENERIC;
            $rosterExportSteps = [
                'breeze' => gettext('Open the tag for each group and export its people to Excel. Include the group name on each membership row.'),
                'churchtrac' => gettext('On the People screen, open Reports and choose Group Reports. Save the member list for each group you plan to import.'),
                'church-community-builder' => gettext('In Groups, open Reports and choose Export All Groups. Use that list to collect the member roster for each group you want to keep.'),
            ];
            require __DIR__ . '/import-source-select.php';
            ?>
        </div>
    </section>

    <div class="card mb-3" id="importSpreadsheet">
        <div class="card-header">
            <h3 class="card-title"><i class="fa-solid fa-file-csv me-2" aria-hidden="true"></i><?= gettext('Import People') ?></h3>
        </div>
        <div class="card-body">
            <p><?= gettext('Upload a CSV from Excel, Google Sheets, or your previous church management system and map columns to ChurchCRM fields.') ?></p>
            <ol>
                <li><?= gettext('Download your CSV template. It has a column for every field on this system, including your custom fields.') ?></li>
                <li><?= gettext('Replace the examples with your own people, then upload the file and check the column mapping.') ?></li>
            </ol>
            <div class="btn-list">
                <a href="<?= $root ?>/admin/import/people" class="btn btn-primary"><?= gettext('Import People') ?></a>
                <a href="<?= $root ?>/admin/api/import/csv/families" class="btn btn-outline-secondary"><?= gettext('Download CSV Template') ?></a>
            </div>
            <div class="text-body-secondary small mt-3">
                <?= gettext('Just trying it out? These practice files hold made-up demo data') ?>:
                <a href="<?= $root ?>/admin/demo/import-pack/people.csv" download><?= gettext('Sample people file') ?></a>
            </div>
        </div>
    </div>

    <div class="card mb-3" id="importRosters">
        <div class="card-header">
            <h3 class="card-title"><i class="fa-solid fa-people-group me-2" aria-hidden="true"></i><?= gettext('Import Group Rosters') ?></h3>
        </div>
        <div class="card-body">
            <p><?= gettext('Add people to groups from a CSV with one membership per row.') ?></p>
            <div class="btn-list">
                <a href="<?= $root ?>/admin/import/rosters" class="btn btn-primary"><?= gettext('Import Group Rosters') ?></a>
            </div>
        </div>
    </div>

    <div class="card mb-3" id="importFinance">
        <div class="card-header">
            <h3 class="card-title"><i class="fa-solid fa-file-invoice-dollar me-2" aria-hidden="true"></i><?= gettext('Import Finance Records') ?></h3>
        </div>
        <div class="card-body">
            <p><?= gettext('Bring in pledges or giving history after your families are in ChurchCRM.') ?></p>
            <div class="btn-list">
                <a href="<?= $root ?>/admin/import/finance" class="btn btn-primary"><?= gettext('Import Finance Records') ?></a>
            </div>
            <div class="text-body-secondary small mt-3">
                <?= gettext('Just trying it out? These practice files hold made-up demo data') ?>:
                <a href="<?= $root ?>/admin/demo/import-pack/giving-detail.csv" download><?= gettext('Sample giving history file') ?></a> ·
                <a href="<?= $root ?>/admin/demo/import-pack/pledges.csv" download><?= gettext('Sample pledges file') ?></a>
            </div>
        </div>
    </div>
</div>

<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
