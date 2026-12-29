<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InputUtils;

/** @var \ChurchCRM\model\ChurchCRM\User|null $owner */
/** @var bool $mayChooseOwner */
$ownerRoot = SystemURLs::getRootPath() . '/admin/system';
?>
<div class="card mb-3" data-cy="owner-card">
    <div class="card-body d-flex flex-wrap align-items-center gap-3">
        <span class="<?= $owner === null ? 'bg-warning' : 'bg-primary' ?> text-white avatar rounded-circle"><i class="fa-solid fa-crown icon"></i></span>
        <div class="flex-fill">
            <?php if ($owner === null): ?>
            <div class="fw-medium"><?= gettext('No Owner yet') ?></div>
            <div class="text-body-secondary"><?= gettext('The Owner can do everything, and other administrators cannot remove them.') ?></div>
            <?php else: ?>
            <div class="fw-medium"><?= gettext('Owner') ?>: <a href="<?= $ownerRoot ?>/users/<?= (int) $owner->getId() ?>"><?= InputUtils::escapeHTML($owner->getFullName()) ?></a></div>
            <div class="text-body-secondary"><?= $owner->canSignIn() ? gettext('Can do everything, and other administrators cannot remove them.') : gettext('The Owner can no longer sign in. Choose a new one.') ?></div>
            <?php endif; ?>
        </div>
        <?php if ($mayChooseOwner): ?>
        <a class="btn <?= $owner === null || !$owner->canSignIn() ? 'btn-primary' : 'btn-outline-primary' ?>" data-cy="choose-owner" href="<?= $ownerRoot ?>/owner"><?= $owner === null ? gettext('Choose the Owner') : gettext('Change the Owner') ?></a>
        <?php endif; ?>
    </div>
</div>
