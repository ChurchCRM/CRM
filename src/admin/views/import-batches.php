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

    <p><?= gettext('Removing an import batch deletes the records it created. Changes to existing records stay in place.') ?></p>

    <?php if ($preview !== null) { ?>
        <div class="card">
            <div class="card-header">
                <h2 class="card-title"><?= InputUtils::escapeHTML($preview['batch']->getSourceFile()) ?></h2>
            </div>
            <div class="card-body">
                <p><?= gettext('These records will be permanently deleted.') ?></p>
                <dl class="row mb-0" id="importBatchRemovalCounts">
                    <?php foreach (array_filter($preview['counts']) as $kind => $count) { ?>
                        <dt class="col-8 col-sm-6"><?= $labels[$kind] ?></dt>
                        <dd class="col-4 col-sm-6" data-kind="<?= InputUtils::escapeAttribute($kind) ?>"><?= (int) $count ?></dd>
                    <?php } ?>
                </dl>
                <?php if (array_sum($preview['counts']) === 0) { ?>
                    <p class="mb-0"><?= gettext('There are no records left to delete from this batch.') ?></p>
                <?php } ?>
                <?php
                $extra = $preview['attached'];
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
                <form method="post" class="btn-list">
                    <input type="hidden" name="csrf_token" value="<?= InputUtils::escapeAttribute(CSRFUtils::generateToken()) ?>">
                    <input type="hidden" name="confirmation" value="<?= InputUtils::escapeAttribute($preview['confirmation']) ?>">
                    <a class="btn" href="<?= $url ?>"><?= gettext('Cancel') ?></a>
                    <button type="submit" class="btn btn-danger"><?= gettext('Remove Import Batch') ?></button>
                </form>
            </div>
        </div>
    <?php } elseif (count($batches) === 0) { ?>
        <p><?= gettext('No import batches yet.') ?></p>
    <?php } else { ?>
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
                                <td><a class="btn btn-outline-danger" href="<?= $url ?>/<?= (int) $batch->getId() ?>"><?= gettext('Review Batch') ?></a></td>
                            </tr>
                        <?php } ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php } ?>
</div>

<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
