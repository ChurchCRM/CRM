<?php

use ChurchCRM\Utils\InputUtils;

/** @var list<array{group: string, rows: list<array{key: string, label: string, allowed: bool, note: ?string}>}> $preview */
?>
<div class="card" id="accessPreview">
    <div class="card-header">
        <h3 class="card-title"><?= gettext('What they can do') ?></h3>
    </div>
    <div class="card-body" id="accessPreviewBody" aria-live="polite">
        <?php foreach ($preview as $group): ?>
        <div class="mb-3">
            <div class="small fw-bold text-uppercase text-secondary mb-1"><?= InputUtils::escapeHTML($group['group']) ?></div>
            <ul class="list-unstyled mb-0">
                <?php foreach ($group['rows'] as $row): ?>
                <li class="d-flex align-items-start py-1" data-cy="preview-row" data-permission="<?= InputUtils::escapeAttribute($row['key']) ?>" data-allowed="<?= $row['allowed'] ? 'true' : 'false' ?>">
                    <i class="fa-solid <?= $row['allowed'] ? 'fa-check text-success' : 'fa-circle-minus text-secondary' ?> me-2 mt-1"></i>
                    <span><?= InputUtils::escapeHTML($row['label']) ?><?php if ($row['note'] !== null): ?><small class="d-block text-secondary"><?= InputUtils::escapeHTML($row['note']) ?></small><?php endif; ?></span>
                </li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php endforeach; ?>
    </div>
    <?php if (!empty($previewFooter)): ?>
    <div class="card-footer small text-secondary"><?= $previewFooter ?></div>
    <?php endif; ?>
</div>
