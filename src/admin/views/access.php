<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$root = SystemURLs::getRootPath();
$tiles = [
    ['id' => 'users', 'value' => $userStats['total'], 'label' => gettext('Total Users'), 'icon' => 'fa-users', 'color' => 'bg-info', 'url' => '/admin/system/users'],
    ['id' => 'roles', 'value' => count($roles), 'label' => gettext('Roles'), 'icon' => 'fa-user-shield', 'color' => 'bg-primary', 'url' => '/admin/system/roles'],
    ['id' => 'locked', 'value' => $userStats['locked'], 'label' => gettext('Locked Users'), 'icon' => 'fa-lock', 'color' => 'bg-warning', 'url' => '/admin/system/users'],
    ['id' => 'two-factor', 'value' => $userStats['twoFactor'], 'label' => gettext('2FA Enabled'), 'icon' => 'fa-shield-halved', 'color' => 'bg-success', 'url' => '/admin/system/users'],
];
?>
<div class="container-fluid">
<div class="row row-cards mb-3">
    <?php foreach ($tiles as $tile): ?>
    <div class="col-6 col-lg-3">
        <a class="card card-sm text-decoration-none h-100" href="<?= $root . $tile['url'] ?>" data-cy="tile-<?= $tile['id'] ?>">
            <div class="card-body">
                <div class="row align-items-center">
                    <div class="col-auto"><span class="<?= $tile['color'] ?> text-white avatar rounded-circle"><i class="fa-solid <?= $tile['icon'] ?> icon"></i></span></div>
                    <div class="col text-body">
                        <div class="fw-medium"><?= (int) $tile['value'] ?></div>
                        <div class="text-body-secondary"><?= $tile['label'] ?></div>
                    </div>
                </div>
            </div>
        </a>
    </div>
    <?php endforeach; ?>
</div>

<?php require __DIR__ . '/partials/owner-card.php'; ?>

<div class="row g-3">
    <div class="col-lg-8 order-2 order-lg-1">
        <div class="card" data-cy="roles-card">
            <div class="card-header">
                <h3 class="card-title"><i class="fa-solid fa-user-shield me-2"></i><?= gettext('Roles') ?></h3>
                <div class="card-actions"><a href="<?= $root ?>/admin/system/roles" class="btn btn-sm btn-outline-primary"><?= gettext('Manage Roles') ?></a></div>
            </div>
            <div class="table-responsive">
                <table class="table table-vcenter card-table">
                    <thead><tr><th><?= gettext('Role') ?></th><th class="text-end"><?= gettext('Users') ?></th></tr></thead>
                    <tbody>
                    <?php foreach ($roles as $key => $role): $count = $holders[$key] ?? 0; ?>
                        <tr data-role="<?= InputUtils::escapeAttribute($key) ?>">
                            <td>
                                <a class="fw-medium" href="<?= $root ?>/admin/system/roles#role-<?= InputUtils::escapeAttribute(str_replace('.', '-', $key)) ?>"><?= InputUtils::escapeHTML($role['name']) ?></a><?php if ($role['disabled']): ?> <span class="badge bg-secondary-lt text-secondary"><?= gettext('Disabled') ?></span><?php endif; ?>
                                <div class="small text-secondary"><?= InputUtils::escapeHTML($role['description']) ?></div>
                            </td>
                            <td class="text-end">
                                <?php if ($count > 0): ?>
                                <a href="<?= $root ?>/admin/system/users?role=<?= rawurlencode($key) ?>"><?= $count ?></a>
                                <?php else: ?>
                                <span class="text-secondary">0</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-4 order-1 order-lg-2">
        <div data-reload-on-save>
            <div id="permissionModel" class="mb-3"
                 data-title="<?= InputUtils::escapeAttribute(gettext('How access is decided')) ?>"
                 data-icon="fa-solid fa-key"
                 data-columns="1"
                 data-csrf-token="<?= InputUtils::escapeAttribute($csrfToken) ?>"
                 data-settings="<?= InputUtils::jsonEncodeForAttribute($modeSettings) ?>"></div>
        </div>

        <div class="card" data-cy="legacy-card">
            <div class="card-header"><h3 class="card-title"><?= gettext('Legacy permissions') ?></h3></div>
            <div class="card-body">
                <?php if (!$legacyHonored): ?>
                <p class="mb-0"><i class="fa-solid fa-circle-check text-success me-2"></i><?= gettext('Only roles grant access.') ?></p>
                <?php elseif ($legacyLogins === []): ?>
                <p class="mb-0"><i class="fa-solid fa-circle-check text-success me-2"></i><?= gettext('No login depends on legacy permissions. You can switch to Roles Only.') ?></p>
                <?php else: ?>
                <p><?= gettext('These logins would lose access under Roles Only. Move them to roles first.') ?></p>
                <ul class="list-unstyled mb-0">
                    <?php foreach (array_slice($legacyLogins, 0, 10, true) as $userId => $userName): ?>
                    <li class="py-1 text-break"><a href="<?= $root ?>/admin/system/users/<?= (int) $userId ?>/edit"><?= InputUtils::escapeHTML($userName) ?></a></li>
                    <?php endforeach; ?>
                </ul>
                <?php if (count($legacyLogins) > 10): ?>
                <a class="d-inline-block mt-2" href="<?= $root ?>/admin/system/users?access=legacy"><?= sprintf(gettext('View all %d'), count($legacyLogins)) ?></a>
                <?php endif; ?>
                <?php endif; ?>
            </div>
            <?php if ($legacyHonored && $legacySwitchCount > 0): ?>
            <div class="card-footer"><a class="btn btn-primary w-100" data-cy="move-to-roles" href="<?= $root ?>/admin/system/access/migrate"><i class="fa-solid fa-user-shield me-2"></i><?= gettext('Move to roles') ?></a></div>
            <?php endif; ?>
        </div>
    </div>
</div>
</div>

<link rel="stylesheet" href="<?= SystemURLs::assetVersioned('/skin/v2/system-settings-panel.min.css') ?>">
<script src="<?= SystemURLs::assetVersioned('/skin/v2/system-settings-panel.min.js') ?>" nonce="<?= SystemURLs::getCSPNonce() ?>"></script>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/admin-settings.min.js') ?>" nonce="<?= SystemURLs::getCSPNonce() ?>"></script>
<?php
require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
