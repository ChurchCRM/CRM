<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\RoleEditorService;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$base = SystemURLs::getRootPath() . '/admin/system/roles';
$locked = $refusal !== null;
?>
<?php if ($sErrorText !== '' || $locked): ?>
<div class="alert alert-danger" role="alert"><i class="fa-solid fa-circle-exclamation me-2"></i><?= InputUtils::escapeHTML($sErrorText !== '' ? $sErrorText : $refusal) ?></div>
<?php endif; ?>
<?php if ($holders > 0): ?>
<div class="alert alert-warning" role="alert" data-cy="role-in-use"><i class="fa-solid fa-users me-2"></i><?= sprintf(ngettext('%d login holds this role. Saving changes what they can do at once.', '%d logins hold this role. Saving changes what they can do at once.', $holders), $holders) ?></div>
<?php endif; ?>

<form method="post" action="<?= $base . ($roleKey === null ? '/new' : '/' . InputUtils::escapeAttribute($roleKey) . '/edit') ?>" id="roleEditorForm">
<?= CSRFUtils::getTokenInputField('role_editor') ?>
<div class="row g-3 align-items-start">
    <div class="col-lg-8">
        <div class="card">
            <div class="card-body">
                <label class="form-label required" for="roleName"><?= gettext('Role name') ?></label>
                <input type="text" class="form-control" id="roleName" name="name" required maxlength="<?= RoleEditorService::MAX_NAME_LENGTH ?>" value="<?= InputUtils::escapeAttribute($roleName) ?>"<?= $locked ? ' disabled' : '' ?>>
                <?php require __DIR__ . '/partials/role-cards.php'; ?>
            </div>
            <div class="card-footer d-flex gap-2">
                <?php if ($roleKey !== null && !$locked): ?>
                <button type="submit" class="btn btn-outline-danger me-auto" id="deleteRole" form="roleDeleteForm"><?= gettext('Delete Role') ?></button>
                <?php endif; ?>
                <a href="<?= $base ?>" class="btn btn-secondary ms-auto"><?= gettext('Cancel') ?></a>
                <button type="submit" class="btn btn-primary" id="saveRole"<?= $locked ? ' disabled' : '' ?>><?= gettext('Save') ?></button>
            </div>
        </div>
    </div>
    <div class="col-lg-4"><?php require __DIR__ . '/partials/access-preview.php'; ?></div>
</div>
</form>
<?php if ($roleKey !== null && !$locked): ?>
<form method="post" action="<?= $base . '/' . InputUtils::escapeAttribute($roleKey) ?>/delete" id="roleDeleteForm"><?= CSRFUtils::getTokenInputField('role_editor') ?></form>
<?php endif; ?>

<script src="<?= SystemURLs::assetVersioned('/skin/v2/user-editor.min.js') ?>" nonce="<?= SystemURLs::getCSPNonce() ?>"></script>
<?php
require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
