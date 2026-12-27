<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$root = SystemURLs::getRootPath();
$sections = [
    ['id' => 'builtinRoles', 'title' => gettext('Built-in roles'), 'help' => gettext('These fit most churches. Disable the ones you do not need, or copy one to start a role of your own.'), 'roles' => $builtinRoles],
    ['id' => 'customRoles', 'title' => gettext('Custom roles'), 'help' => gettext('Roles your church made. Edit one to change what everyone who holds it can do.'), 'roles' => $customRoles],
];
if ($disabledRoles !== []) {
    $sections[] = ['id' => 'disabledRoles', 'title' => gettext('Disabled roles'), 'help' => gettext('Nobody can be given these. People who still have one get nothing from it until you enable it again.'), 'roles' => $disabledRoles];
}
$csrfField = CSRFUtils::getTokenInputField('role_status');
?>
<div class="container-fluid">
<?php if ($sErrorText !== ''): ?>
<div class="alert alert-danger" role="alert"><i class="fa-solid fa-circle-exclamation me-2"></i><?= InputUtils::escapeHTML($sErrorText) ?></div>
<?php endif; ?>
<?php foreach ($sections as $section): ?>
<section id="<?= $section['id'] ?>">
<h3 class="mb-1"><?= $section['title'] ?></h3>
<p class="text-secondary"><?= $section['help'] ?></p>
<?php if ($section['roles'] === []): ?>
<div class="card mb-4" data-cy="no-custom-roles">
    <div class="card-body text-center py-4">
        <p class="text-secondary<?= $canCreate ? '' : ' mb-0' ?>"><?= gettext('No custom roles yet. Make one that matches a job at your church, such as Front Office.') ?></p>
        <?php if ($canCreate): ?>
        <a class="btn btn-primary" href="<?= $root ?>/admin/system/roles/new"><i class="fa-solid fa-plus me-2"></i><?= gettext('New Role') ?></a>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>
<div class="row g-3 mb-4">
    <?php foreach ($section['roles'] as $role): $long = count($role['permissions']) > 8; ?>
    <div class="col-md-6 col-xl-4">
        <div class="card h-100" id="role-<?= InputUtils::escapeAttribute(str_replace('.', '-', $role['key'])) ?>" data-cy="role" data-role="<?= InputUtils::escapeAttribute($role['key']) ?>">
            <div class="card-body">
                <div class="d-flex align-items-start mb-2">
                    <h4 class="card-title mb-0 me-2 text-break"><?= InputUtils::escapeHTML($role['name']) ?></h4>
                    <span class="badge ms-auto <?= $role['custom'] ? 'bg-primary-lt text-primary' : 'bg-secondary-lt text-secondary' ?>"><?= $role['custom'] ? gettext('Custom') : gettext('Built-in') ?></span>
                </div>
                <p class="text-secondary"><?= InputUtils::escapeHTML($role['description']) ?></p>
                <?php if ($long): ?>
                <details><summary><?= sprintf(gettext('Show all %d permissions'), count($role['permissions'])) ?></summary>
                <?php endif; ?>
                <ul class="list-unstyled mb-0">
                    <?php foreach ($role['permissions'] as $permission): ?>
                    <li class="py-1"><i class="fa-solid fa-check text-success me-2"></i><?= InputUtils::escapeHTML($permission) ?></li>
                    <?php endforeach; ?>
                </ul>
                <?php if ($long): ?></details><?php endif; ?>
            </div>
            <div class="card-footer d-flex align-items-center gap-2">
                <?php $holderText = sprintf(ngettext('%d user', '%d users', $role['holders']), $role['holders']); ?>
                <?php if ($role['holders'] > 0): ?>
                <a class="me-auto" data-cy="role-holders" href="<?= $root ?>/admin/system/users?role=<?= rawurlencode($role['key']) ?>"><?= $holderText ?></a>
                <?php else: ?>
                <span class="me-auto text-secondary" data-cy="role-holders"><?= $holderText ?></span>
                <?php endif; ?>
                <?php if ($role['key'] === 'owner' && $mayChooseOwner): ?>
                <a class="btn btn-sm btn-outline-primary" data-cy="choose-owner" href="<?= $root ?>/admin/system/owner"><?= $role['holders'] === 0 ? gettext('Choose the Owner') : gettext('Change the Owner') ?></a>
                <?php endif; ?>
                <?php if ($role['changeable']): ?>
                <form method="post" action="<?= $root ?>/admin/system/roles/<?= InputUtils::escapeAttribute($role['key']) ?>/<?= $role['disabled'] ? 'enable' : 'disable' ?>"<?= $role['disabled'] ? '' : ' class="js-disable-role"' ?>>
                    <?= $csrfField ?>
                    <button type="submit" class="btn btn-sm btn-outline-secondary" data-cy="role-<?= $role['disabled'] ? 'enable' : 'disable' ?>"><?= $role['disabled'] ? gettext('Enable') : gettext('Disable') ?></button>
                </form>
                <?php endif; ?>
                <?php if ($role['copyable'] && !$role['disabled']): ?>
                <a class="btn btn-sm btn-outline-primary" data-cy="role-copy" href="<?= $root ?>/admin/system/roles/new?from=<?= rawurlencode($role['key']) ?>"><?= gettext('Copy') ?></a>
                <?php endif; ?>
                <?php if ($role['custom']): ?>
                <a class="btn btn-sm btn-primary" data-cy="role-edit" href="<?= $root ?>/admin/system/roles/<?= InputUtils::escapeAttribute($role['key']) ?>/edit"><?= gettext('Edit') ?></a>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
</div>
</section>
<?php endforeach; ?>
</div>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/user-editor.min.js') ?>" nonce="<?= SystemURLs::getCSPNonce() ?>"></script>
<?php
require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
