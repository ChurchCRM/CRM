<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$url = SystemURLs::getRootPath() . '/admin/import/batches';
?>

<div class="container-fluid" id="importBatches">
    <?php if ($flash !== null) { ?>
        <div class="alert alert-<?= InputUtils::escapeAttribute($flash['class']) ?>" role="alert">
            <?= InputUtils::escapeHTML($flash['message']) ?>
        </div>
    <?php } ?>

    <?php if ($verification !== null) {
        $batch = $verification['batch'];
        $removing = [];
        foreach ($verification['counts'] as $row) {
            if ($row['landed'] > 0) {
                $removing[] = $row['label'] . ': ' . $row['landed'];
            }
        }
        ?>
        <div class="card mb-3">
            <div class="card-header">
                <div>
                    <h2 class="card-title text-break"><?= InputUtils::escapeHTML($batch->getSourceFile()) ?></h2>
                    <div class="text-secondary"><?= InputUtils::escapeHTML(DateTimeUtils::formatDate($batch->getCreatedAt(), true)) ?></div>
                </div>
            </div>
            <div class="card-body">
                <?php if ($verification['rows'] !== null) { ?>
                    <p id="importBatchRows"><?= sprintf(gettext('Rows in the file: %d'), (int) $verification['rows']) ?></p>
                <?php } ?>
                <?php if ($verification['unusedValuesTotal'] > 0) { ?>
                    <div class="alert alert-warning" role="status" id="importBatchUnusedNotice">
                        <?= sprintf(ngettext(
                            'This import could not use %d value from the file. It is listed below.',
                            'This import could not use %d values from the file. They are listed below.',
                            $verification['unusedValuesTotal']
                        ), $verification['unusedValuesTotal']) ?>
                    </div>
                <?php } ?>
                <?php if ($verification['differences'] === []) { ?>
                    <?php if ($verification['unusedValuesTotal'] === 0) { ?>
                    <div class="alert alert-success" role="status" id="importBatchMatches">
                        <?= gettext('Everything this import added is in ChurchCRM.') ?>
                    </div>
                    <?php } ?>
                <?php } else { ?>
                    <div class="alert alert-warning" role="status">
                        <h3 class="alert-title"><?= gettext('Some records changed after the import') ?></h3>
                        <ul class="mb-0" id="importBatchDifferences">
                            <?php foreach ($verification['differences'] as $difference) { ?>
                                <li><?= InputUtils::escapeHTML($difference) ?></li>
                            <?php } ?>
                        </ul>
                    </div>
                <?php } ?>
            </div>
            <?php if ($verification['counts'] !== [] || $verification['giving'] !== []) { ?>
                <div class="table-responsive">
                    <table class="table table-vcenter card-table" id="importBatchCounts">
                        <thead>
                            <tr>
                                <th scope="col"><?= gettext('Record') ?></th>
                                <th scope="col" class="text-end"><?= gettext('Import Added') ?></th>
                                <th scope="col" class="text-end"><?= gettext('In ChurchCRM Now') ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ([...$verification['counts'], ...$verification['giving']] as $kind => $row) { ?>
                                <tr data-kind="<?= InputUtils::escapeAttribute($kind) ?>">
                                    <th scope="row"><?= InputUtils::escapeHTML($row['label']) ?></th>
                                    <td class="text-end" data-count="expected"><?= InputUtils::escapeHTML((string) ($row['expected'] ?? '—')) ?></td>
                                    <td class="text-end" data-count="landed"><?= InputUtils::escapeHTML((string) $row['landed']) ?></td>
                                </tr>
                            <?php } ?>
                        </tbody>
                    </table>
                </div>
            <?php } ?>
        </div>

        <?php if ($verification['unusedValues'] !== []) { ?>
            <div class="card mb-3">
                <div class="card-header">
                    <h3 class="card-title"><?= gettext('Values Not Imported') ?></h3>
                </div>
                <div class="card-body">
                    <p><?= gettext('For values that can only be imported when a family is created, edit the family record. For other values, review the reason before retrying the import.') ?></p>
                    <?php if ($verification['unusedValuesTotal'] > count($verification['unusedValues'])) { ?>
                        <p id="importBatchUnusedShown"><?= sprintf(gettext('Showing the first %1$d of %2$d.'), count($verification['unusedValues']), $verification['unusedValuesTotal']) ?></p>
                    <?php } ?>
                </div>
                <div class="table-responsive">
                    <table class="table table-vcenter card-table" id="importBatchUnusedValues">
                        <thead>
                            <tr>
                                <th scope="col"><?= gettext('CSV Row') ?></th>
                                <th scope="col"><?= gettext('Name') ?></th>
                                <th scope="col"><?= gettext('Field') ?></th>
                                <th scope="col"><?= gettext('Value') ?></th>
                                <th scope="col"><?= gettext('Problem') ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($verification['unusedValues'] as $item) { ?>
                                <tr>
                                    <td><?= (int) ($item['line'] ?? 0) ?></td>
                                    <td class="text-break"><?= InputUtils::escapeHTML((string) ($item['name'] ?? '')) ?></td>
                                    <td class="text-break"><?= InputUtils::escapeHTML((string) ($item['field'] ?? '')) ?></td>
                                    <td class="text-break"><?= InputUtils::escapeHTML((string) ($item['value'] ?? '')) ?></td>
                                    <td class="text-break"><?= InputUtils::escapeHTML((string) ($item['problem'] ?? '')) ?></td>
                                </tr>
                            <?php } ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php } ?>

        <?php foreach ([
            'skipped' => [gettext('Rows Not Imported'), 'importBatchSkipped'],
            'notes' => [gettext('Existing Records'), 'importBatchNotes'],
        ] as $section => [$heading, $id]) {
            if ($verification[$section] === []) {
                continue;
            }
            ?>
            <div class="card mb-3">
                <div class="card-header">
                    <h3 class="card-title"><?= $heading ?></h3>
                </div>
                <div class="card-body">
                    <div id="<?= $id ?>">
                        <?php foreach ($verification[$section] as $reason => $item) { ?>
                            <dl class="row mb-0">
                                <dt class="col-9 col-sm-8 fw-normal"><?= InputUtils::escapeHTML($item['label']) ?></dt>
                                <dd class="col-3 col-sm-4 text-end text-sm-start" data-reason="<?= InputUtils::escapeAttribute($reason) ?>"><?= (int) $item['count'] ?></dd>
                            </dl>
                            <?php if ($item['rows'] !== []) { ?>
                                <p class="text-secondary small mb-2" data-rows="<?= InputUtils::escapeAttribute($reason) ?>">
                                    <span class="visually-hidden"><?= gettext('CSV Row') ?></span>
                                    <?= InputUtils::escapeHTML(implode(', ', $item['rows'])) ?>
                                </p>
                            <?php } ?>
                        <?php } ?>
                    </div>
                    <?php if ($section === 'skipped' && !empty($verification['skippedCsv'])) { ?>
                        <a class="btn btn-outline-primary mt-3" id="importBatchSkippedDownload" href="<?= $url ?>/<?= (int) $batch->getId() ?>/skipped.csv">
                            <i class="fa-solid fa-download me-2"></i><?= gettext('Download CSV') ?>
                        </a>
                    <?php } ?>
                    <?php if ($section === 'notes' && $verification['updatedPeople'] !== []) { ?>
                        <?php if ($verification['updatedPeopleTotal'] > count($verification['updatedPeople'])) { ?>
                            <p class="mt-3 mb-2" id="importBatchUpdatedShown"><?= sprintf(gettext('Showing the first %1$d of %2$d.'), count($verification['updatedPeople']), $verification['updatedPeopleTotal']) ?></p>
                        <?php } ?>
                        <ul class="mt-3 mb-0" id="importBatchUpdatedPeople">
                            <?php foreach ($verification['updatedPeople'] as $person) { ?>
                                <li><a href="<?= InputUtils::escapeAttribute($person['url']) ?>"><?= InputUtils::escapeHTML($person['name']) ?></a><?php if ($person['deceased']) { ?><span class="badge bg-secondary-lt text-secondary ms-1"><?= gettext('Deceased') ?></span><?php } ?></li>
                            <?php } ?>
                        </ul>
                    <?php } ?>
                </div>
            </div>
        <?php } ?>

        <?php if ($verification['families'] !== []) { ?>
            <div class="card mb-3">
                <div class="card-header">
                    <h3 class="card-title"><?= gettext('Spot-Check a Few Families') ?></h3>
                </div>
                <div class="card-body">
                    <p><?= gettext('Open these families and compare them with your old system.') ?></p>
                    <ul class="mb-0" id="importBatchFamilies">
                        <?php foreach ($verification['families'] as $family) { ?>
                            <li><a href="<?= InputUtils::escapeAttribute($family['url']) ?>"><?= InputUtils::escapeHTML($family['name']) ?></a></li>
                        <?php } ?>
                    </ul>
                </div>
            </div>
        <?php } ?>

        <?php $blockers = $verification['blockers']; ?>
        <?php if ($blockers['records'] !== []) { ?>
            <div class="card mb-3" id="importBatchBlockers">
                <div class="card-header">
                    <h3 class="card-title"><?= gettext('Before You Can Remove This Batch') ?></h3>
                </div>
                <div class="card-body">
                    <p><?= gettext('These records still use data from this import. Open each one to remove or reassign it.') ?></p>
                    <?php if ($blockers['batches'] !== []) { ?>
                        <h4><?= gettext('Import batches to remove first') ?></h4>
                        <ul id="importBatchDependents">
                            <?php foreach ($blockers['batches'] as $item) { ?>
                                <li class="text-break"><a href="<?= InputUtils::escapeAttribute($item['url']) ?>"><?= InputUtils::escapeHTML($item['name']) ?></a></li>
                            <?php } ?>
                        </ul>
                    <?php } ?>
                    <?php foreach ($blockers['records'] as $blocker) { ?>
                        <h4 class="mt-3"><?= InputUtils::escapeHTML(mb_ucfirst($blocker['label'])) ?></h4>
                        <?php if ($blocker['help'] !== null) { ?>
                            <p><?= InputUtils::escapeHTML($blocker['help']) ?></p>
                        <?php } ?>
                        <ul class="mb-1">
                            <?php foreach ($blocker['items'] as $item) { ?>
                                <li class="text-break"><a href="<?= InputUtils::escapeAttribute($item['url']) ?>"><?= InputUtils::escapeHTML($item['name']) ?></a></li>
                            <?php } ?>
                        </ul>
                        <?php if ($blocker['total'] > count($blocker['items'])) { ?>
                            <p class="text-secondary"><?= sprintf(gettext('Showing the first %1$d of %2$d.'), count($blocker['items']), $blocker['total']) ?></p>
                        <?php } ?>
                    <?php } ?>
                </div>
            </div>
        <?php } ?>

        <div class="card">
            <div class="card-header">
                <h3 class="card-title"><?= gettext('Remove Import Batch') ?></h3>
            </div>
            <div class="card-body">
                <p class="mb-0"><?= $verification['restorable'] > 0
                    ? gettext('Removing an import batch deletes the records it created and puts back the details it changed on existing people. Details edited after the import stay as they are.')
                    : gettext('Removing an import batch deletes the records it created. Changes to existing records stay in place.') ?></p>
                <?php if ($verification['restorable'] > 0) { ?>
                    <p class="mt-2 mb-0" id="importBatchRestorable"><?= sprintf(gettext('Existing people whose earlier details will be put back: %d'), $verification['restorable']) ?></p>
                <?php } ?>
                <?php if (!$verification['removable']) { ?>
                    <p class="mt-2 mb-0"><?= gettext('There are no records left to delete from this batch.') ?></p>
                <?php } ?>
                <?php
                $extra = $verification['attached'];
                $showExtra = $extra['logins'] !== [] || $extra['customValues'] > 0 || $extra['properties'] > 0;
                if ($showExtra) {
                    ?>
                    <div class="alert alert-warning mt-3 mb-0" role="alert" id="importBatchExtraDeletions">
                        <p><?= gettext('Removing these people and families also deletes data added after the import.') ?></p>
                        <dl class="row mb-0">
                            <?php if ($extra['logins'] !== []) { ?>
                                <dt class="col-12"><?= gettext('Login Accounts') ?></dt>
                                <dd class="col-12">
                                    <ul class="mb-0" data-kind="logins">
                                        <?php foreach ($extra['logins'] as $login) {
                                            $loginLabel = $login['userName'];
                                            if ($login['personName'] !== '') {
                                                $loginLabel .= ' (' . $login['personName'] . ')';
                                            }
                                            ?>
                                            <li class="text-break" data-username="<?= InputUtils::escapeAttribute($login['userName']) ?>"><?= InputUtils::escapeHTML($loginLabel) ?></li>
                                        <?php } ?>
                                    </ul>
                                </dd>
                            <?php } ?>
                            <?php if ($extra['customValues'] > 0) { ?>
                                <dt class="col-8 col-sm-6"><?= gettext('Custom Field Values') ?></dt>
                                <dd class="col-4 col-sm-6" data-kind="custom_values"><?= (int) $extra['customValues'] ?></dd>
                            <?php } ?>
                            <?php if ($extra['properties'] > 0) { ?>
                                <dt class="col-8 col-sm-6"><?= gettext('Property Assignments') ?></dt>
                                <dd class="col-4 col-sm-6" data-kind="later_properties"><?= (int) $extra['properties'] ?></dd>
                            <?php } ?>
                        </dl>
                    </div>
                <?php } ?>
            </div>
            <div class="card-footer">
                <?php
                $confirmMessage = '';
                if ($removing !== []) {
                    $extraParts = [];
                    if ($extra['logins'] !== []) {
                        $extraParts[] = gettext('Login Accounts') . ': ' . count($extra['logins']);
                    }
                    if ($extra['customValues'] > 0) {
                        $extraParts[] = gettext('Custom Field Values') . ': ' . (int) $extra['customValues'];
                    }
                    if ($extra['properties'] > 0) {
                        $extraParts[] = gettext('Property Assignments') . ': ' . (int) $extra['properties'];
                    }
                    $confirmMessage = sprintf(gettext('Delete what the import of %1$s created? %2$s. This cannot be undone.'), $batch->getSourceFile(), implode(', ', $removing));
                    if ($extraParts !== []) {
                        $confirmMessage .= ' ' . gettext('Removing these people and families also deletes data added after the import.') . ' ' . implode(', ', $extraParts) . '.';
                    }
                }
                if ($verification['restorable'] > 0) {
                    $restoreMessage = sprintf(gettext('Existing people whose earlier details will be put back: %d'), $verification['restorable']) . '.';
                    $confirmMessage = $confirmMessage === ''
                        ? sprintf(gettext('Undo the import of %s?'), $batch->getSourceFile()) . ' ' . $restoreMessage . ' ' . gettext('This cannot be undone.')
                        : $confirmMessage . ' ' . $restoreMessage;
                }
                ?>
                <form method="post" class="btn-list"<?php if ($confirmMessage !== '') { ?> data-confirm="<?= InputUtils::escapeAttribute($confirmMessage) ?>"<?php } ?>>
                    <input type="hidden" name="csrf_token" value="<?= InputUtils::escapeAttribute(CSRFUtils::generateToken()) ?>">
                    <input type="hidden" name="confirmation" value="<?= InputUtils::escapeAttribute($verification['confirmation']) ?>">
                    <a class="btn" href="<?= $url ?>"><?= gettext('Back') ?></a>
                    <button type="submit" class="btn btn-danger"><?= gettext('Remove Import Batch') ?></button>
                </form>
            </div>
        </div>
    <?php } elseif (count($batches) === 0) { ?>
        <p><?= gettext('No import batches yet.') ?></p>
    <?php } else { ?>
        <p><?= gettext('Removing an import batch deletes the records it created and puts back the details it changed on existing people. Details edited after the import stay as they are.') ?></p>
        <div class="card">
            <div class="table-responsive">
                <table class="table table-vcenter card-table">
                    <thead>
                        <tr>
                            <th scope="col"><?= gettext('Source File') ?></th>
                            <th scope="col"><?= gettext('Import Date') ?></th>
                            <th scope="col"><?= gettext('Records Created') ?></th>
                            <th scope="col"><span class="visually-hidden"><?= gettext('Actions') ?></span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($batches as $batch) {
                            $counts = array_filter(json_decode($batch->getRecordCounts() ?? '[]', true));
                            ?>
                            <tr data-batch-id="<?= (int) $batch->getId() ?>">
                                <th scope="row" class="text-break"><?= InputUtils::escapeHTML($batch->getSourceFile()) ?></th>
                                <td><?= InputUtils::escapeHTML(DateTimeUtils::formatDate($batch->getCreatedAt(), true)) ?></td>
                                <td>
                                    <dl class="mb-0">
                                        <?php foreach ($counts as $kind => $count) { ?>
                                            <div class="d-flex gap-2">
                                                <dt><?= $labels[$kind] ?></dt>
                                                <dd class="mb-0" data-kind="<?= InputUtils::escapeAttribute($kind) ?>"><?= (int) $count ?></dd>
                                            </div>
                                        <?php } ?>
                                    </dl>
                                    <?php if ($counts === []) { ?>
                                        <span>0</span>
                                    <?php } ?>
                                </td>
                                <td><a class="btn" href="<?= $url ?>/<?= (int) $batch->getId() ?>"><?= gettext('Check Import') ?></a></td>
                            </tr>
                        <?php } ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php } ?>
</div>

<script src="<?= SystemURLs::assetVersioned('/skin/v2/admin-import-batches.min.js') ?>" nonce="<?= SystemURLs::getCSPNonce() ?>"></script>
<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
