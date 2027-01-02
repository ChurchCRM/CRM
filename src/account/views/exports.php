<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\Export\ExportJobService;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\view\PageHeader;

$sPageTitle = gettext('My Exports');
$aBreadcrumbs = PageHeader::breadcrumbs([
    [gettext('My Account'), '/account'],
    [gettext('My Exports')],
]);

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$statusLabel = static function (string $status): string {
    return match ($status) {
        'ready' => gettext('Ready'),
        'failed' => gettext('Failed'),
        default => gettext('Preparing'),
    };
};
?>
<div class="card" id="my-exports">
    <div class="card-header">
        <h2 class="card-title mb-0"><?= gettext('My Exports') ?></h2>
    </div>
    <div class="card-body">
        <?php if (!empty($started) && array_intersect(array_column($exports, 'status'), [ExportJobService::PENDING, ExportJobService::RUNNING]) !== []) : ?>
            <div class="alert alert-info" role="status">
                <?= gettext('Preparing your export. You can keep working.') ?>
            </div>
        <?php endif; ?>
        <p class="text-secondary"><?= gettext('An export is removed 24 hours after it finishes.') ?></p>
        <?php if ($exports === []) : ?>
            <p class="mb-0"><?= gettext('You have no exports.') ?></p>
        <?php else : ?>
            <div class="table-responsive">
                <table class="table table-vcenter table-stack-md-down">
                    <thead>
                        <tr>
                            <th><?= gettext('Name') ?></th>
                            <th><?= gettext('Status') ?></th>
                            <th><?= gettext('Date') ?></th>
                            <th><span class="visually-hidden"><?= gettext('Actions') ?></span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($exports as $export) :
                            $id = (int) $export['id'];
                            $status = (string) $export['status'];
                            $title = (string) $export['title'];
                            ?>
                            <tr data-export-id="<?= $id ?>">
                                <td id="export-name-<?= $id ?>" data-label="<?= InputUtils::escapeAttribute(gettext('Name')) ?>"><?= InputUtils::escapeHTML($title) ?></td>
                                <td data-export-status="<?= InputUtils::escapeAttribute($status) ?>" data-label="<?= InputUtils::escapeAttribute(gettext('Status')) ?>"><?= InputUtils::escapeHTML($statusLabel($status)) ?>
                                    <?php if ($status === 'failed' && (string) $export['error'] !== '') : ?>
                                        <div class="small text-danger"><?= InputUtils::escapeHTML((string) $export['error']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td data-label="<?= InputUtils::escapeAttribute(gettext('Date')) ?>"><?= InputUtils::escapeHTML(DateTimeUtils::formatDate((string) $export['created'], true)) ?></td>
                                <td class="text-lg-end" data-export-actions data-label="<?= InputUtils::escapeAttribute(gettext('Actions')) ?>">
                                    <?php if ($status === 'ready' && !empty($export['allowed'])) : ?>
                                        <a id="export-download-<?= $id ?>" aria-labelledby="export-download-<?= $id ?> export-name-<?= $id ?>" class="btn btn-primary btn-sm" href="<?= InputUtils::escapeAttribute($sRootPath . '/api/exports/' . $id . '/file') ?>"><?= gettext('Download') ?></a>
                                    <?php elseif ($status === 'ready') : ?>
                                        <span class="text-danger"><?= gettext('Access Denied') ?></span>
                                    <?php endif; ?>
                                    <?php if ($status === 'failed') : ?>
                                        <form method="post" action="<?= InputUtils::escapeAttribute($sRootPath . '/account/exports/' . $id . '/retry') ?>" class="d-inline">
                                            <?= CSRFUtils::getTokenInputField('export_retry') ?>
                                            <button type="submit" id="export-retry-<?= $id ?>" aria-labelledby="export-retry-<?= $id ?> export-name-<?= $id ?>" class="btn btn-outline-secondary btn-sm"><?= gettext('Try Again') ?></button>
                                        </form>
                                    <?php endif; ?>
                                    <form method="post" action="<?= InputUtils::escapeAttribute($sRootPath . '/account/exports/' . $id . '/delete') ?>" class="d-inline">
                                        <?= CSRFUtils::getTokenInputField('export_delete') ?>
                                        <button type="submit" id="export-delete-<?= $id ?>" aria-labelledby="export-delete-<?= $id ?> export-name-<?= $id ?>" class="btn btn-outline-danger btn-sm"><?= gettext('Delete') ?></button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php
require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
