<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$root = SystemURLs::getRootPath();
?>
<div class="container-fluid">
<?php if ($moved > 0): ?>
<div class="alert alert-success" role="status" data-cy="moved"><i class="fa-solid fa-circle-check me-2"></i><?= sprintf(ngettext('%d person moved to roles.', '%d people moved to roles.', $moved), $moved) ?></div>
<?php endif; ?>
<?php foreach ($errors as $error): ?>
<div class="alert alert-danger" role="alert"><i class="fa-solid fa-circle-exclamation me-2"></i><?= InputUtils::escapeHTML($error) ?></div>
<?php endforeach; ?>

<?php if ($people === []): ?>
<div class="card" data-cy="nobody-left">
    <div class="card-body text-center py-4">
        <p><i class="fa-solid fa-circle-check text-success me-2"></i><?= match (true) {
            !$honored => gettext('Only roles grant access.'),
            $remaining > 0 => gettext('This person has no old permissions.'),
            default => gettext('Nobody has old permissions. You can turn them off for good in Users & Roles.'),
        } ?></p>
        <a class="btn btn-primary" href="<?= $root ?>/admin/system/access"><?= gettext('Users & Roles') ?></a>
    </div>
</div>
<?php else: ?>
<form method="post" action="<?= $root ?>/admin/system/access/migrate" id="moveToRolesForm" class="card">
    <?= CSRFUtils::getTokenInputField('role_migration') ?>
    <div class="card-body">
        <p class="mb-0"><?= gettext('These people get their access from the old permissions.') ?> <?= gettext('Each suggestion is the closest role, with what the person would gain or lose.') ?> <?= gettext('Tick the ones you agree with.') ?> <?= gettext('If none fits, choose other roles for the person, or make a role of your own first.') ?></p>
    </div>
    <div class="table-responsive">
        <table class="table table-vcenter card-table">
            <thead>
                <tr>
                    <th class="w-1"><input type="checkbox" class="form-check-input" id="moveAll" aria-label="<?= gettext('Select everyone') ?>"></th>
                    <th><?= gettext('Person') ?></th>
                    <th><?= gettext('Old permissions') ?></th>
                    <th><?= gettext('Suggested roles') ?></th>
                    <th><?= gettext('What changes') ?></th>
                    <th class="w-1"></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($people as $person): ?>
                <tr data-user="<?= $person['id'] ?>">
                    <td>
                        <?php if ($person['roles'] !== [] || $person['losses'] === []): ?>
                        <input type="checkbox" class="form-check-input" name="users[]" id="move-<?= $person['id'] ?>" value="<?= $person['id'] ?>" data-name="<?= InputUtils::escapeAttribute($person['name']) ?>">
                        <input type="hidden" name="confirmed[<?= $person['id'] ?>]" value="<?= InputUtils::escapeAttribute(implode(',', $person['roleKeys'])) ?>">
                        <?php endif; ?>
                    </td>
                    <td>
                        <label for="move-<?= $person['id'] ?>" class="fw-medium"><?= InputUtils::escapeHTML($person['name']) ?></label>
                        <?php if ($person['isYou']): ?><span class="badge bg-secondary-lt text-secondary ms-1"><?= gettext('You') ?></span><?php endif; ?>
                        <div class="small text-secondary text-break"><?= InputUtils::escapeHTML($person['userName']) ?></div>
                    </td>
                    <td class="small text-secondary" data-cy="old-permissions"><?= InputUtils::escapeHTML(implode(', ', $person['old'])) ?></td>
                    <td data-cy="suggested-roles">
                        <?php foreach ($person['roles'] as $role): ?>
                        <span class="badge bg-primary-lt text-primary me-1 mb-1"><?= InputUtils::escapeHTML($role) ?></span>
                        <?php endforeach; ?>
                        <?php if ($person['roles'] === []): ?>
                        <span class="text-secondary"><?= $person['losses'] === [] ? gettext('Their roles already cover this') : gettext('No role fits') ?></span>
                        <?php endif; ?>
                    </td>
                    <td class="small">
                        <?php foreach ([['gains', gettext('Gains'), 'text-warning'], ['losses', gettext('Loses'), 'text-danger']] as [$change, $label, $color]): ?>
                        <?php if ($person[$change] !== []): ?>
                        <details data-cy="<?= $change ?>"><summary class="<?= $color ?>"><?= $label ?>: <?= count($person[$change]) ?></summary><?= InputUtils::escapeHTML(implode(', ', $person[$change])) ?></details>
                        <?php endif; ?>
                        <?php endforeach; ?>
                        <?php if ($person['gains'] === [] && $person['losses'] === []): ?>
                        <span class="text-success"><?= gettext('Same access') ?></span>
                        <?php endif; ?>
                    </td>
                    <td class="text-nowrap"><a href="<?= $root ?>/admin/system/users/<?= $person['id'] ?>/edit"><?= gettext('Choose other roles') ?></a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="card-footer text-end">
        <a href="<?= $root ?>/admin/system/access" class="btn btn-secondary me-2"><?= gettext('Cancel') ?></a>
        <button type="submit" class="btn btn-primary" id="moveToRoles"><?= gettext('Move to roles') ?></button>
    </div>
</form>
<?php endif; ?>
</div>

<script src="<?= SystemURLs::assetVersioned('/skin/v2/user-editor.min.js') ?>" nonce="<?= SystemURLs::getCSPNonce() ?>"></script>
<?php
require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
