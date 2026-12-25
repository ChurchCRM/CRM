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
        <p class="text-secondary"><?= gettext('Everyone with a login can view people and families. Give this person the roles they need.') ?></p>

        <?php foreach ($roleGroups as $group): ?>
        <h4 class="mt-3 mb-2"><?= InputUtils::escapeHTML($group['group']) ?></h4>
        <div class="row g-2">
            <?php foreach ($group['roles'] as $role):
                $roleId = 'role-' . str_replace('.', '-', $role['key']);
                $disabled = $role['reason'] !== null;
            ?>
            <div class="col-12 col-md-6">
                <div class="d-flex flex-column h-100" data-cy="role-card" data-role="<?= InputUtils::escapeAttribute($role['key']) ?>">
                <label class="form-selectgroup-item d-block flex-fill">
                    <input type="checkbox" class="form-selectgroup-input" name="roles[]" id="<?= $roleId ?>" value="<?= InputUtils::escapeAttribute($role['key']) ?>"<?= $role['checked'] ? ' checked' : '' ?><?= $disabled ? ' disabled aria-describedby="' . $roleId . '-reason"' : '' ?>>
                    <span class="form-selectgroup-label d-flex align-items-start text-start h-100 p-3">
                        <span class="me-3 pt-1"><span class="form-selectgroup-check"></span></span>
                        <span class="flex-fill">
                            <span class="fw-bold text-body"><?= InputUtils::escapeHTML($role['name']) ?></span>
                            <?php if ($role['sensitive']): ?>
                            <span class="badge bg-warning-lt ms-1"><?= gettext('Needs approval') ?></span>
                            <?php endif; ?>
                            <span class="d-block small text-secondary mt-1"><?= InputUtils::escapeHTML($role['description']) ?></span>
                        </span>
                    </span>
                </label>
                <?php if ($disabled): ?>
                <div class="small text-warning mt-1" id="<?= $roleId ?>-reason" data-cy="role-reason"><i class="fa-solid fa-lock me-1"></i><?= InputUtils::escapeHTML($role['reason']) ?></div>
                <?php endif; ?>
                </div>
                <?php if ($disabled && $role['checked']): ?>
                <input type="hidden" name="roles[]" value="<?= InputUtils::escapeAttribute($role['key']) ?>">
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endforeach; ?>

        <?php if (!empty($legacySwitches)): ?>
        <hr>
        <h4 class="mb-1"><?= gettext('Legacy permissions') ?></h4>
        <p class="text-secondary small">
            <?= $legacyHonored
                ? gettext('These switches from before roles still grant access. Turn one off to remove it, and give a role instead. They cannot be turned back on.')
                : gettext('The permission model is Roles Only, so these switches grant nothing. Turn them off to clean up.') ?>
        </p>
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
    <div class="card-footer small text-secondary">
        <?= gettext('Changes take effect at the next login.') ?>
    </div>
</div>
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

<script src="<?= SystemURLs::assetVersioned('/skin/v2/user-editor.min.js') ?>" nonce="<?= SystemURLs::getCSPNonce() ?>"></script>
<?php
require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
