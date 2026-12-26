<?php

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$root = SystemURLs::getRootPath() . '/admin/system';
?>
<div class="container-fluid">
<?php if ($sErrorText !== ''): ?>
<div class="alert alert-danger" role="alert"><i class="fa-solid fa-circle-exclamation me-2"></i><?= InputUtils::escapeHTML($sErrorText) ?></div>
<?php endif; ?>
<form method="post" action="<?= $root ?>/owner" id="chooseOwnerForm" class="card">
    <?= CSRFUtils::getTokenInputField('choose_owner') ?>
    <div class="card-body">
        <p><?= $owner === null || !$owner->canSignIn()
            ? gettext('The Owner can do everything, including finance and private notes. Only the Owner can hand this over later, so choose the person who is responsible for ChurchCRM at your church.')
            : gettext('The new Owner can do everything, and only they can hand it over again. You stay an administrator and keep any roles you have. Old permissions from before roles are turned off.') ?></p>
        <?php if ($candidates === []): ?>
        <p class="mb-0 text-secondary" data-cy="no-candidates"><?= gettext('There is no other administrator who can sign in. Make someone an administrator first.') ?></p>
        <?php else: ?>
        <fieldset class="mb-3">
            <legend class="form-label required"><?= gettext('Administrators') ?></legend>
            <?php foreach ($candidates as $candidate): $id = (int) $candidate->getId(); ?>
            <label class="form-check mb-2">
                <input type="radio" class="form-check-input" name="owner" value="<?= $id ?>" required<?= $id === $selected ? ' checked' : '' ?>>
                <span class="form-check-label fw-medium"><?= InputUtils::escapeHTML($candidate->getFullName()) ?><?php if ($id === $actorId): ?> <span class="badge bg-secondary-lt text-secondary ms-1"><?= gettext('You') ?></span><?php endif; ?></span>
                <span class="form-check-description text-break"><?= InputUtils::escapeHTML($candidate->getUserName()) ?> · <?= gettext('Last Login') ?>: <?= (int) $candidate->getLoginCount() === 0 ? gettext('Never') : $candidate->getLastLogin(SystemConfig::getValue('sDateTimeFormat')) ?></span>
            </label>
            <?php endforeach; ?>
        </fieldset>
        <?php if ($needsPassword): ?>
        <label class="form-label required" for="ownerPassword"><?= gettext('Your password') ?></label>
        <input type="password" class="form-control" id="ownerPassword" name="password" required autocomplete="current-password">
        <?php endif; ?>
        <div class="form-text"><?= gettext('Every administrator is told about this change by email, and so is the church email address.') ?></div>
        <?php endif; ?>
    </div>
    <div class="card-footer text-end">
        <a href="<?= $root ?>/access" class="btn btn-secondary me-2"><?= gettext('Cancel') ?></a>
        <?php if ($candidates !== []): ?><button type="submit" class="btn btn-primary" id="saveOwner"><?= gettext('Make Owner') ?></button><?php endif; ?>
    </div>
</form>
</div>
<?php
require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
