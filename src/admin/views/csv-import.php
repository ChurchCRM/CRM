<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\ImportSourceProfiles;
use ChurchCRM\Service\SystemService;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\InputUtils;

$rosterImport ??= false;
// Upload, column matching, and preview. Roster adds person matching before the preview. The summary is not a step.
$importStepTotal = $rosterImport ? 4 : 3;
$importPreviewStep = $importStepTotal;
require SystemURLs::getDocumentRoot() . '/Include/Header.php';
?>

<?php if (!$rosterImport): ?>
<!-- How It Works -->
<div class="card mb-3">
    <div class="card-header">
        <h3 class="card-title"><i class="fa-solid fa-circle-info me-2"></i><?= gettext('How the People Import Works') ?></h3>
    </div>
    <div class="card-body">
        <div class="row g-3">
            <div class="col-md-4">
                <div class="card card-sm h-100">
                    <div class="card-body">
                        <h4 class="card-title text-primary"><i class="fa-solid fa-download me-2"></i><?= gettext('1. Download the template') ?></h4>
                        <p class="text-secondary mb-0"><?= gettext('The template already contains every column you can map — the core Person/Family fields plus each custom field and property your site defines.') ?></p>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card card-sm h-100">
                    <div class="card-body">
                        <h4 class="card-title text-info"><i class="fa-solid fa-table me-2"></i><?= gettext('2. Fill in your data') ?></h4>
                        <p class="text-secondary mb-0"><?= gettext('Each row is one person. People in the same family share the same FamilyID number. Leave columns blank when you have no value for them.') ?></p>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card card-sm h-100">
                    <div class="card-body">
                        <h4 class="card-title text-success"><i class="fa-solid fa-upload me-2"></i><?= gettext('3. Upload and map') ?></h4>
                        <p class="text-secondary mb-0"><?= gettext('ChurchCRM matches each column by name automatically. Anything it cannot match is marked Needs a Match — choose a field or leave it as Ignore.') ?></p>
                    </div>
                </div>
            </div>
        </div>
        <details class="mt-3" id="csv-template-example">
            <summary class="fw-bold"><?= gettext('See example rows') ?></summary>
            <p class="text-secondary mt-2 mb-2"><?= gettext('The template starts empty. These rows only show how to fill it in: John and Jane share the same FamilyID (1), so they become one family, and Alice has none, so she gets a family of her own.') ?></p>
            <div class="table-responsive">
                <table class="table table-sm table-bordered mb-0">
                    <thead><tr><th>FamilyID</th><th>FirstName</th><th>LastName</th><th>FamilyRole</th><th>Email</th><th>BirthDate</th></tr></thead>
                    <tbody>
                        <tr><td>1001</td><td>John</td><td>Smith</td><td>Head of Household</td><td>john.smith@example.com</td><td>1980-05-12</td></tr>
                        <tr><td>1001</td><td>Jane</td><td>Smith</td><td>Spouse</td><td>jane.smith@example.com</td><td>1982-08-20</td></tr>
                        <tr><td></td><td>Alice</td><td>Walker</td><td></td><td>alice.walker@example.com</td><td>1990-02-02</td></tr>
                    </tbody>
                </table>
            </div>
        </details>
        <div class="alert alert-info mt-3 mb-0">
            <div class="d-flex">
                <div><i class="fa-solid fa-lightbulb fs-3 me-2"></i></div>
                <div>
                    <h4 class="alert-title mb-1"><?= gettext('Custom fields and properties are supported') ?></h4>
                    <div class="text-secondary">
                        <?= gettext('The template already includes a column for every Person/Family custom field and for every property you have defined. If you add columns manually, just use the exact name of the custom field or property as the column header and the importer will match it automatically.') ?>
                        <ul class="mb-0 mt-2">
                            <li><?= gettext('Yes/no fields accept yes, no, true, false, 1, or 0.') ?></li>
                            <li><?= gettext('Date fields accept YYYY-MM-DD or M/D/YYYY. Use 0000-MM-DD or M/D for a month and day with no year.') ?></li>
                            <li><?= gettext('Custom field columns you have not configured are ignored — nothing is created on the fly.') ?></li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Upload -->
<div class="card border-top border-warning border-3" id="upload-card">
    <div class="card-header">
        <?php
        $importStep = 1;
        $importStepTitle = gettext('Upload CSV');
        $importStepIcon = 'fa-upload';
        require __DIR__ . '/import-step-heading.php';
        ?>
    </div>
    <div class="card-body">
        <form id="csv-import-form" enctype="multipart/form-data" data-csrf="<?= InputUtils::escapeAttribute(CSRFUtils::generateToken()) ?>" data-import-mode="<?= $rosterImport ? 'roster' : 'csv' ?>" data-max-bytes="<?= (int) SystemService::getMaxUploadFileSize(false) ?>" data-too-large="<?= InputUtils::escapeAttribute(sprintf(gettext('File size exceeds the server limit of %s'), SystemService::getMaxUploadFileSize())) ?>">
            <?php if ($rosterImport): ?>
                <p>
                    <?= gettext('Include the group name and the person’s External Person ID, full name, or separate first and last name columns. Add a role column if you have one.') ?>
                    <a href="<?= InputUtils::escapeAttribute(SystemURLs::getRootPath() . '/admin/demo/import-pack/group-roster.csv') ?>" download><?= gettext('Sample group roster file') ?></a>
                </p>
            <?php else: ?>
                <?php
                $importSource = ImportSourceProfiles::GENERIC;
                require __DIR__ . '/import-source-select.php';
                ?>
            <?php endif; ?>
            <div class="mb-3 mb-3">
                <div id="dropzone" class="dropzone-area text-center p-5 rounded">
                    <input type="file" name="csvFile" id="csvFile" class="d-none" accept=".csv">
                    <i class="fa-solid fa-file-arrow-up fa-4x text-body-secondary mb-3 d-block"></i>
                    <p class="mb-1 fw-bold"><?= gettext('Drag and drop your CSV file here') ?></p>
                    <p class="text-body-secondary mb-0"><?= gettext('or click to browse') ?></p>
                    <small class="text-body-secondary"><?= gettext('Accepted format: .csv') ?></small>
                    <small class="text-body-secondary d-block" id="upload-limit"><?= gettext('Maximum upload size') ?>: <?= InputUtils::escapeHTML(SystemService::getMaxUploadFileSize()) ?></small>
                </div>
                <div id="fileInfo" class="alert alert-success mt-3 d-none">
                    <i class="fa-solid fa-file-csv me-2"></i>
                    <strong id="fileName"></strong>
                    <span class="text-body-secondary ms-2">(<span id="fileSize"></span>)</span>
                </div>
            </div>
            <button type="submit" class="btn btn-warning w-100">
                <i class="fa-solid fa-upload me-2"></i><?= gettext('Upload CSV') ?>
            </button>
        </form>
    </div>
</div>

<!-- Upload Status -->
<div class="card d-none" id="status-card">
    <div class="card-body">
        <div id="statusRunning" class="text-center py-4 d-none">
            <div class="spinner-border text-warning mb-3 admin-spinner-lg" role="status">
                <span class="visually-hidden"><?= gettext('Loading...') ?></span>
            </div>
            <p class="mb-0 fw-bold text-warning"><?= gettext('Uploading, please wait...') ?></p>
        </div>
        <div id="statusError" class="text-center py-4 d-none">
            <i class="fa-solid fa-circle-xmark fa-3x text-danger mb-3"></i>
            <p class="mb-2 fw-bold text-danger"><?= gettext('Upload failed.') ?></p>
            <p class="text-body-secondary" id="errorMessage"></p>
        </div>
    </div>
</div>

<!-- Import summary -->
<div class="card border-top border-success border-3 d-none" id="summary-card">
    <div class="card-header d-flex align-items-center">
        <h3 class="card-title"><i class="fa-solid fa-circle-check me-2"></i><?= gettext('Import Complete') ?></h3>
    </div>
    <?php if (!$rosterImport): ?>
    <div class="card-body">
        <div class="row row-cols-2 row-cols-md-4 g-2 text-center">
            <div class="col">
                <div class="card-sm">
                    <div class="card-body">
                        <h3 class="card-title"><i class="fa-solid fa-person me-2 text-success"></i><?= gettext('Added') ?></h3>
                        <div class="h2 m-0 text-success" id="summary-imported">0</div>
                    </div>
                </div>
            </div>
            <div class="col">
                <div class="card-sm">
                    <div class="card-body">
                        <h3 class="card-title"><i class="fa-solid fa-person me-2 text-success"></i><?= gettext('Updated') ?></h3>
                        <div class="h2 m-0 text-success" id="summary-updated">0</div>
                    </div>
                </div>
            </div>
            <div class="col">
                <div class="card-sm">
                    <div class="card-body">
                        <h3 class="card-title"><i class="fa-solid fa-house-user me-2 text-primary"></i><?= gettext('Families') ?></h3>
                        <div class="h2 m-0 text-primary" id="summary-families">0</div>
                    </div>
                </div>
            </div>
            <div class="col">
                <div class="card-sm">
                    <div class="card-body">
                        <h3 class="card-title"><i class="fa-solid fa-triangle-exclamation me-2 text-warning"></i><?= gettext('Skipped') ?></h3>
                        <div class="h2 m-0 text-warning" id="summary-skipped">0</div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="card-body pt-0 d-none" id="summary-household-notice">
        <div class="alert alert-info mb-0">
            <?= gettext('Households that already existed were left unchanged. Address, home phone, envelope, wedding date, custom fields and properties apply only to new households. Edit an existing household on its own page.') ?>
        </div>
    </div>
    <?php endif; ?>
    <div class="card-body d-none" id="summary-skipped-reasons"></div>
    <?php if (!$rosterImport): ?>
    <div class="card-body d-none" id="duplicate-summary">
        <dl class="row mb-0">
            <dt class="col-sm-8"><?= gettext('Duplicates Found') ?></dt>
            <dd class="col-sm-4" id="summary-duplicates-found"></dd>
            <dt class="col-sm-8"><?= gettext('Used Existing Record') ?></dt>
            <dd class="col-sm-4" id="summary-duplicates-existing"></dd>
            <dt class="col-sm-8"><?= gettext('Kept Both') ?></dt>
            <dd class="col-sm-4" id="summary-duplicates-kept"></dd>
        </dl>
    </div>
    <?php endif; ?>
    <div class="card-body d-none" id="group-summary">
        <dl class="row mb-0">
            <dt class="col-sm-8"><?= gettext('Memberships Added') ?></dt>
            <dd class="col-sm-4" id="summary-memberships-added"></dd>
            <dt class="col-sm-8"><?= gettext('Existing Memberships Skipped') ?></dt>
            <dd class="col-sm-4" id="summary-memberships-skipped"></dd>
            <dt class="col-sm-8"><?= gettext('Groups Created') ?></dt>
            <dd class="col-sm-4" id="summary-groups-created"></dd>
            <dt class="col-sm-8"><?= gettext('Rows with Unresolved Groups') ?></dt>
            <dd class="col-sm-4" id="summary-unresolved-groups"></dd>
            <?php if ($rosterImport): ?>
                <dt class="col-sm-8"><?= gettext('Rows with Unmatched People') ?></dt>
                <dd class="col-sm-4" id="summary-unmatched-people"></dd>
            <?php endif; ?>
        </dl>
        <div id="summary-blocked-teachers" class="d-none mt-3">
            <h4><?= gettext('Teacher Rows Skipped') ?></h4>
            <p><?= gettext('The teachers of these classes are managed in Ministries. These rows add no membership.') ?></p>
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead>
                        <tr>
                            <th scope="col"><?= gettext('CSV Row') ?></th>
                            <th scope="col"><?= gettext('Name') ?></th>
                            <th scope="col"><?= gettext('Group') ?></th>
                            <th scope="col"><?= gettext('Ministry') ?></th>
                            <th scope="col"><?= gettext('Team') ?></th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>
        </div>
    </div>
    <?php if (!$rosterImport): ?>
    <div class="card-body d-none" id="summary-unused-values">
        <div class="alert alert-warning" role="status" id="summary-unused-notice"></div>
        <h4><?= gettext('Values Not Imported') ?></h4>
        <p><?= gettext('For values that can only be imported when a family is created, edit the family record. For other values, review the reason before retrying the import.') ?></p>
        <p id="summary-unused-shown" class="d-none"></p>
        <div class="table-responsive">
            <table class="table table-sm mb-0">
                <thead>
                    <tr>
                        <th scope="col"><?= gettext('CSV Row') ?></th>
                        <th scope="col"><?= gettext('Name') ?></th>
                        <th scope="col"><?= gettext('Field') ?></th>
                        <th scope="col"><?= gettext('Value') ?></th>
                        <th scope="col"><?= gettext('Problem') ?></th>
                    </tr>
                </thead>
                <tbody></tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>
    <div class="card-footer">
        <a href="#" class="btn btn-outline-primary me-2 d-none" id="summary-skipped-download" data-batch-url="<?= SystemURLs::getRootPath() ?>/admin/import/batches/">
            <i class="fa-solid fa-download me-2"></i><?= gettext('Download CSV') ?>
        </a>
        <a href="#" class="btn btn-primary me-2" id="summary-check-import" data-batch-url="<?= SystemURLs::getRootPath() ?>/admin/import/batches/">
            <i class="fa-solid fa-list-check me-2"></i><?= gettext('Check Import') ?>
        </a>
        <?php if ($rosterImport): ?>
        <a href="<?= SystemURLs::getRootPath() ?>/groups/" class="btn btn-success">
            <i class="fa-solid fa-people-group me-2"></i><?= gettext('View Groups') ?>
        </a>
        <?php else: ?>
        <a href="<?= SystemURLs::getRootPath() ?>/people/list" class="btn btn-success">
            <i class="fa-solid fa-people-group me-2"></i><?= gettext('View People') ?>
        </a>
        <?php endif; ?>
        <button class="btn btn-outline-secondary ms-2" id="restart-import-summary">
            <i class="fa-solid fa-rotate-left me-2"></i><?= gettext('Import Another File') ?>
        </button>
    </div>
</div>

<!-- Column matching -->
<div class="card d-none" id="mapping-card">
    <div class="card-header">
        <?php
        $importStep = 2;
        $importStepTitle = gettext('Check the Column Matches');
        $importStepIcon = 'fa-table-columns';
        require __DIR__ . '/import-step-heading.php';
        ?>
    </div>
    <div class="card-body">
        <?php if (!$rosterImport): ?>
            <p><strong id="people-import-source-name"></strong></p>
            <p><?= gettext('Check where each column will go in ChurchCRM. You can change any match for this import.') ?></p>
        <?php endif; ?>
        <p class="mb-3">
            <span class="badge bg-green-lt text-green me-2"><i class="fa-solid fa-check me-1"></i><?= gettext('Matched') ?></span><?= gettext('Matched to a ChurchCRM field automatically.') ?>
            <span class="badge bg-warning text-dark ms-3 me-2"><i class="fa-solid fa-triangle-exclamation me-1"></i><?= gettext('Needs a Match') ?></span><?= gettext('No match found — choose a field or leave as Ignore.') ?>
        </p>
        <div class="table-responsive">
            <table class="table table-sm table-bordered mb-0">
                <thead>
                    <tr>
                        <th><?= gettext('CSV Column') ?></th>
                        <th><?= gettext('Sample Data') ?></th>
                        <th><?= gettext('Status') ?></th>
                        <th><?= gettext('Map to Field') ?></th>
                    </tr>
                </thead>
                <tbody id="mapping-tbody"></tbody>
            </table>
        </div>
        <div class="mt-3 d-none" id="group-mapping">
            <label class="form-label" for="import-group-type"><?= gettext('Group Type for New Groups') ?></label>
            <select class="form-select" id="import-group-type">
                <option value=""><?= gettext('Select a Group Type') ?></option>
            </select>
            <?php if ($rosterImport): ?>
                <p class="form-text mb-0"><?= gettext('Map the group and person columns. ChurchCRM checks External Person ID first, then the exact first and last name.') ?></p>
                <p class="form-text mb-0"><?= gettext('Each group uses its default role when the role is blank or missing from its role list.') ?></p>
            <?php else: ?>
                <p class="form-text mb-0"><?= gettext('Separate multiple group names with semicolons. Enter one role name per row. Each group uses its default role when the role is blank or missing from its role list.') ?></p>
                <p class="form-text mb-0"><?= gettext('Use External Person IDs to distinguish people who share a name. The preview shows which people will be reused and which rows will be skipped because the match is ambiguous.') ?></p>
            <?php endif; ?>
        </div>
    </div>
    <div class="card-footer">
        <input type="hidden" id="mapping-token">
        <button class="btn btn-primary" id="execute-import">
            <i class="fa-solid fa-file-import me-2"></i><?= gettext('Import Data') ?>
        </button>
        <button class="btn btn-primary d-none" id="preview-import"><?= $rosterImport ? gettext('Match People') : gettext('Preview import') ?></button>
        <button class="btn btn-outline-secondary ms-2" id="restart-import">
            <i class="fa-solid fa-rotate-left me-2"></i><?= gettext('Start Over') ?>
        </button>
    </div>
</div>

<?php if ($rosterImport): ?>
<div class="card d-none" id="roster-match-card">
    <div class="card-header">
        <?php
        $importStep = 3;
        $importStepTitle = gettext('Resolve Unmatched People');
        $importStepIcon = '';
        require __DIR__ . '/import-step-heading.php';
        ?>
    </div>
    <div class="card-body">
        <p><?= gettext('Choose an existing person for each row you want to include. Leave a selection blank to skip that row.') ?></p>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col"><?= gettext('CSV Row') ?></th>
                        <th scope="col"><?= gettext('Name or ID in File') ?></th>
                        <th scope="col"><?= gettext('Group') ?></th>
                        <th scope="col"><?= gettext('Person') ?></th>
                    </tr>
                </thead>
                <tbody id="roster-match-rows"></tbody>
            </table>
        </div>
    </div>
    <div class="card-footer d-flex flex-wrap gap-2">
        <button class="btn btn-primary" id="preview-resolved-roster"><?= gettext('Preview import') ?></button>
        <button class="btn btn-outline-secondary edit-import-mapping"><?= gettext('Back to Mapping') ?></button>
    </div>
</div>
<?php endif; ?>

<div class="card d-none" id="group-preview-card">
    <div class="card-header">
        <?php
        $importStep = $importPreviewStep;
        $importStepTitle = gettext('Preview import');
        $importStepIcon = '';
        require __DIR__ . '/import-step-heading.php';
        ?>
    </div>
    <div class="card-body">
        <?php if ($rosterImport): ?>
        <p id="preview-unmatched-people" class="d-none"></p>
        <div class="table-responsive">
            <table class="table table-sm mb-0">
                <thead>
                    <tr>
                        <th scope="col"><?= gettext('Group') ?></th>
                        <th scope="col"><?= gettext('Status') ?></th>
                        <th scope="col"><?= gettext('Memberships to Add') ?></th>
                        <th scope="col"><?= gettext('Existing Memberships Skipped') ?></th>
                    </tr>
                </thead>
                <tbody id="preview-roster-groups"></tbody>
            </table>
        </div>
        <div id="preview-roster-rows-section" class="d-none mt-3">
            <h4><?= gettext('Roster Rows') ?></h4>
            <p class="text-body-secondary small"><?= gettext('Review each matched person, group, and role. Change a person to override an automatic match before importing.') ?></p>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th scope="col"><?= gettext('CSV Row') ?></th>
                            <th scope="col"><?= gettext('Person') ?></th>
                            <th scope="col"><?= gettext('Group') ?></th>
                            <th scope="col"><?= gettext('Role') ?></th>
                            <th scope="col"><?= gettext('Status') ?></th>
                        </tr>
                    </thead>
                    <tbody id="preview-roster-rows"></tbody>
                </table>
            </div>
        </div>
        <?php else: ?>
        <div id="duplicate-review" class="d-none mb-3">
            <h4 id="duplicate-review-title" tabindex="-1"><?= gettext('Likely Duplicates') ?></h4>
            <p><?= gettext('These look like the same person. Choose what to do for each row. For a matching External Person ID, update the existing record or keep both with the ID on the existing record.') ?></p>
            <p><?= gettext('For name and contact matches, Use existing record keeps the person’s details unchanged. New people with the same Family ID join that person’s family when there is one clear match.') ?></p>
            <div class="alert alert-warning d-none" role="alert" id="duplicate-update-warning">
                <?= gettext('Removing an import batch deletes the records it created and puts back the details it changed on existing people. Details edited after the import stay as they are.') ?>
            </div>
            <button type="button" class="btn btn-outline-primary mb-3" id="accept-duplicate-recommendations"><?= gettext('Accept All Recommendations') ?></button>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th scope="col"><?= gettext('CSV Row') ?></th>
                            <th scope="col"><?= gettext('Name') ?></th>
                            <th scope="col"><?= gettext('Matched Person') ?></th>
                            <th scope="col"><?= gettext('Action') ?></th>
                        </tr>
                    </thead>
                    <tbody id="duplicate-review-rows"></tbody>
                </table>
            </div>
        </div>
        <div id="preview-new-groups" class="d-none">
            <h4><?= gettext('Groups to Create') ?></h4>
            <ul id="preview-group-names"></ul>
        </div>
        <p id="preview-existing-groups" class="d-none"><?= gettext('This import will create no groups.') ?></p>
        <div id="preview-people-review" class="d-none mb-3">
            <h4><?= gettext('Review Person Matches') ?></h4>
            <p id="preview-ambiguous-people-help" class="d-none"><?= gettext('To import skipped rows, correct them in the CSV and upload it again. If you have already imported this file, upload only the skipped rows.') ?></p>
            <p id="preview-repeated-name-help" class="d-none"><?= gettext('Name repeated in the file: give rows for the same person the same External Person ID. Give different people different IDs.') ?></p>
            <p id="preview-existing-name-help" class="d-none"><?= gettext('Name already in ChurchCRM: add the group membership in ChurchCRM, or enter that person’s External Person ID if you also want to update their details from the CSV. A new ID adds another person.') ?></p>
            <p id="preview-shared-external-id-help" class="d-none"><?= gettext('External Person ID matches multiple people in ChurchCRM: correct the External Person IDs stored in ChurchCRM so each person has their own ID, or add the group membership in ChurchCRM.') ?></p>
            <p id="preview-new-namesake-help" class="d-none"><?= gettext('Rows with a blank Group and no External Person ID add a new person. Remove the row if the person exists, or use their External Person ID to update their details from the CSV.') ?></p>
            <div class="table-responsive" id="preview-people-review-table">
                <table class="table table-sm mb-0">
                    <thead>
                        <tr>
                            <th scope="col"><?= gettext('CSV Row') ?></th>
                            <th scope="col"><?= gettext('Name') ?></th>
                            <th scope="col"><?= gettext('Matched Person') ?></th>
                        </tr>
                    </thead>
                    <tbody id="preview-people-review-rows"></tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>
        <p class="d-none mb-0" id="preview-unresolved-groups"></p>
        <ul class="d-none mt-2 mb-0" id="preview-unresolved-group-details"></ul>
        <div id="preview-blocked-teachers" class="d-none mt-3">
            <h4><?= gettext('Teacher Rows Skipped') ?></h4>
            <p><?= gettext('The teachers of these classes are managed in Ministries. These rows add no membership.') ?></p>
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead>
                        <tr>
                            <th scope="col"><?= gettext('CSV Row') ?></th>
                            <th scope="col"><?= gettext('Name') ?></th>
                            <th scope="col"><?= gettext('Group') ?></th>
                            <th scope="col"><?= gettext('Ministry') ?></th>
                            <th scope="col"><?= gettext('Team') ?></th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>
        </div>
        <div id="preview-unknown-roles" class="d-none mt-3">
            <h4><?= gettext('Unrecognized Group Roles') ?></h4>
            <p><?= gettext("These groups have no role with this name. New memberships from these rows get the group's default role unless you correct the file.") ?></p>
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead>
                        <tr>
                            <th scope="col"><?= gettext('CSV Row') ?></th>
                            <th scope="col"><?= gettext('Name') ?></th>
                            <th scope="col"><?= gettext('Group') ?></th>
                            <th scope="col"><?= gettext('Group Role') ?></th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>
            </div>
        </div>
    </div>
    <div class="card-footer d-flex flex-wrap gap-2">
        <button class="btn btn-primary" id="execute-group-import"><?= gettext('Import Data') ?></button>
        <?php if ($rosterImport): ?>
            <button class="btn btn-outline-secondary d-none" id="edit-roster-matches"><?= gettext('Back to People Matching') ?></button>
        <?php endif; ?>
        <button class="btn btn-outline-secondary edit-import-mapping" id="edit-import-mapping"><?= gettext('Back to Mapping') ?></button>
    </div>
</div>

<script src="<?= SystemURLs::assetVersioned('/skin/v2/csv-import.min.js') ?>"></script>

<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
