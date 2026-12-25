<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

?>

<form method="post" action="<?= InputUtils::escapeAttribute($formAction) ?>" id="userEditorForm" data-user-id="<?= (int) $editorUserId ?>" data-held-roles="<?= (int) $heldRoleCount ?>">
<?= CSRFUtils::getTokenInputField('user_editor') ?>

<?php if (!empty($sErrorText)): ?>
<div class="alert alert-danger alert-dismissible" role="alert">
    <i class="fa-solid fa-circle-exclamation me-2"></i><?= InputUtils::escapeHTML($sErrorText) ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>

<?php if (!$bEmailEnabled): ?>
<div class="alert alert-warning d-flex align-items-center" role="alert">
    <i class="fa-solid fa-triangle-exclamation me-2 fs-3"></i>
    <div class="flex-grow-1">
        <strong><?= gettext('Email is disabled') ?></strong>
        <div class="text-secondary"><?= gettext('New users will not receive a welcome email, and the generated password is never displayed. After creating the account, set one from System Users using Change Password — or configure email first.') ?></div>
    </div>
    <a href="<?= SystemURLs::getRootPath() ?>/admin/email" class="btn btn-warning ms-3">
        <i class="fa-solid fa-envelope me-1"></i><?= gettext('Set Up Email') ?>
    </a>
</div>
<?php endif; ?>

<div class="card">
    <div class="card-header">
        <h3 class="card-title"><?= gettext('Account') ?></h3>
    </div>
    <div class="card-body">
        <?php if ($showPersonSelect): ?>
        <div class="row mb-3">
            <label class="col-sm-3 col-form-label"><?= gettext('Person') ?></label>
            <div class="col-sm-9">
                <select name="PersonID" id="personSelect" class="form-select">
                    <option value="" disabled selected>— <?= gettext('Select a person') ?> —</option>
                    <?php foreach ($people as $p): ?>
                    <option value="<?= $p->getId() ?>"><?= InputUtils::escapeHTML($p->getLastName() . ', ' . $p->getFirstName()) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <?php else: ?>
        <input type="hidden" name="PersonID" value="<?= (int) $editorPersonId ?>">
        <div class="row mb-3">
            <label class="col-sm-3 col-form-label"><?= gettext('User') ?></label>
            <div class="col-sm-9">
                <div class="form-control-plaintext"><?= InputUtils::escapeHTML($sUser) ?></div>
            </div>
        </div>
        <?php endif; ?>

        <div class="row mb-3">
            <label class="col-sm-3 col-form-label" for="UserName"><?= gettext('Login Name') ?></label>
            <div class="col-sm-9">
                <input type="text" name="UserName" id="UserName" value="<?= InputUtils::escapeAttribute($sUserName) ?>" class="form-control" maxlength="50">
            </div>
        </div>
    </div>
</div>

<div class="row g-3 mt-0 align-items-start">
<div class="col-lg-8">
<div class="card" id="roleCard">
    <div class="card-header">
        <h3 class="card-title"><?= gettext('Roles') ?></h3>
    </div>
    <div class="card-body">
        <?php if ($isOwner): ?>
        <div class="alert alert-info" role="status" data-cy="is-owner"><i class="fa-solid fa-crown me-2"></i><?= gettext('This person is the Owner and can do everything, so their roles cannot be changed.') ?></div>
        <?php else: ?>
        <p class="text-secondary"><?= gettext('A role is a job, and one person can hold several. Tick every job this person does: they get everything those roles allow, added together. With no role, they can still view people and families.') ?></p>
        <?php endif; ?>
        <?php if ($canMakeOwner): ?>
        <div class="alert alert-warning d-flex flex-wrap align-items-center gap-3" role="status">
            <div class="flex-fill"><i class="fa-solid fa-crown me-2"></i><?= gettext('ChurchCRM has no Owner yet. This administrator can be the Owner.') ?></div>
            <button type="submit" class="btn btn-warning" id="makeOwner" form="makeOwnerForm"><?= gettext('Make Owner') ?></button>
        </div>
        <?php endif; ?>

        <?php require __DIR__ . '/partials/role-cards.php'; ?>

        <?php if (!$isOwner && !empty($legacySwitches)): ?>
        <hr>
        <h4 class="mb-1"><?= gettext('Legacy permissions') ?></h4>
        <p class="text-secondary small">
            <?= $legacyHonored
                ? gettext('These old permissions still give access. Move them to roles to keep the same access, or turn one off to take that access away.')
                : gettext('The permission model is Roles Only, so these switches grant nothing. Turn them off to clean up.') ?>
        </p>
        <?php if ($legacyHonored): ?>
        <a class="btn btn-sm btn-outline-primary mb-3" data-cy="move-to-roles" href="<?= SystemURLs::getRootPath() ?>/admin/system/access/migrate?user=<?= (int) $editorUserId ?>"><i class="fa-solid fa-user-shield me-2"></i><?= gettext('Move to roles') ?></a>
        <?php endif; ?>
        <?php foreach ($legacySwitches as $switch): $switchId = 'legacy-' . str_replace('.', '-', $switch['key']); ?>
        <?php $disabled = $switch['reason'] !== null; ?>
        <label class="form-check form-switch mb-2">
            <input class="form-check-input" type="checkbox" name="legacy[]" id="<?= $switchId ?>" value="<?= InputUtils::escapeAttribute($switch['key']) ?>"<?= $switch['kept'] ? ' checked' : '' ?><?= $disabled ? ' disabled aria-describedby="' . $switchId . '-reason"' : '' ?>>
            <span class="form-check-label"><?= InputUtils::escapeHTML($switch['name']) ?></span>
        </label>
        <?php if ($disabled): ?>
        <div class="small text-warning mb-2" id="<?= $switchId ?>-reason" data-cy="legacy-reason"><i class="fa-solid fa-lock me-1"></i><?= InputUtils::escapeHTML($switch['reason']) ?></div>
        <?php if ($switch['kept']): ?>
        <input type="hidden" name="legacy[]" value="<?= InputUtils::escapeAttribute($switch['key']) ?>">
        <?php endif; ?>
        <?php endif; ?>
        <?php endforeach; ?>
        <?php endif; ?>
    </div>
    <div class="card-footer text-end">
        <a href="<?= SystemURLs::getRootPath() ?>/admin/system/users" class="btn btn-secondary me-2"><?= gettext('Cancel') ?></a>
        <button type="submit" class="btn btn-primary" id="SaveButton" name="save"><?= gettext('Save') ?></button>
    </div>
</div>
</div>

<div class="col-lg-4">
<?php $previewFooter = gettext('Changes take effect at the next login.'); require __DIR__ . '/partials/access-preview.php'; ?>
</div>
</div>

<?php if (!$isNew && !empty($configRows)): ?>
<div class="card mt-3">
    <div class="card-header">
        <h3 class="card-title"><?= gettext('User Config') ?></h3>
    </div>
    <div class="card-body">
        <div class="alert alert-info mb-3">
            <i class="fa-solid fa-circle-info me-2"></i><?= gettext('Set Permission to True to allow this user to change the setting themselves.') ?>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                <tr>
                    <th><?= gettext('Permission') ?></th>
                    <th><?= gettext('Variable name') ?></th>
                    <th><?= gettext('Current Value') ?></th>
                    <th><?= gettext('Notes') ?></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($configRows as $row): ?>
                <tr>
                    <td>
                        <select class="form-select form-select-sm" name="new_permission[<?= (int) $row['id'] ?>]">
                            <option value="FALSE"<?= $row['permission'] !== 'TRUE' ? ' selected' : '' ?>><?= gettext('False') ?></option>
                            <option value="TRUE"<?= $row['permission'] === 'TRUE' ? ' selected' : '' ?>><?= gettext('True') ?></option>
                        </select>
                    </td>
                    <td><?= InputUtils::escapeHTML($row['name']) ?></td>
                    <td>
                        <?php if ($row['type'] === 'text'): ?>
                        <input type="text" class="form-control form-control-sm" maxlength="255" name="new_value[<?= (int) $row['id'] ?>]" value="<?= InputUtils::escapeAttribute($row['value']) ?>">
                        <?php elseif ($row['type'] === 'textarea'): ?>
                        <textarea class="form-control form-control-sm" rows="3" name="new_value[<?= (int) $row['id'] ?>]"><?= InputUtils::escapeHTML($row['value']) ?></textarea>
                        <?php elseif ($row['type'] === 'number' || $row['type'] === 'date'): ?>
                        <input type="text" class="form-control form-control-sm" maxlength="15" name="new_value[<?= (int) $row['id'] ?>]" value="<?= InputUtils::escapeAttribute($row['value']) ?>">
                        <?php elseif ($row['type'] === 'boolean'): ?>
                        <select class="form-select form-select-sm" name="new_value[<?= (int) $row['id'] ?>]">
                            <option value=""<?= !$row['value'] ? ' selected' : '' ?>><?= gettext('False') ?></option>
                            <option value="1"<?= $row['value'] ? ' selected' : '' ?>><?= gettext('True') ?></option>
                        </select>
                        <?php endif; ?>
                        <input type="hidden" name="type[<?= (int) $row['id'] ?>]" value="<?= InputUtils::escapeAttribute($row['type']) ?>">
                    </td>
                    <td class="text-body-secondary"><?= InputUtils::escapeHTML(gettext($row['tooltip'])) ?></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <div class="card-footer text-end">
        <a href="<?= SystemURLs::getRootPath() ?>/admin/system/users" class="btn btn-secondary me-2"><?= gettext('Cancel') ?></a>
        <button type="submit" class="btn btn-primary" name="save"><?= gettext('Save') ?></button>
    </div>
</div>
<?php endif; ?>

</form>
<?php if ($canMakeOwner): ?>
<form method="post" action="<?= SystemURLs::getRootPath() ?>/admin/system/owner" id="makeOwnerForm"><?= CSRFUtils::getTokenInputField('choose_owner') ?><input type="hidden" name="owner" value="<?= (int) $editorUserId ?>"></form>
<?php endif; ?>

<script src="<?= SystemURLs::assetVersioned('/skin/v2/user-editor.min.js') ?>" nonce="<?= SystemURLs::getCSPNonce() ?>"></script>
<?php
require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
