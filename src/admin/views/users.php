<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\Service\UserService;
use ChurchCRM\Service\OwnerService;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

// Initialize UserService
$userService = new UserService();

// Get all users and statistics
$rsUsers = $userService->getAllUsers();
if ($filterIds !== null) {
    $rsUsers = array_filter($rsUsers->getData(), static fn (User $user): bool => in_array((int) $user->getId(), $filterIds, true));
}
$userStats = $userService->getUserStats();

$bEmailEnabled = SystemConfig::isEmailEnabled();

?>
<div class="container-fluid">
    <?php if (!$bEmailEnabled) { ?>
    <div class="alert alert-warning d-flex align-items-center" role="alert">
        <i class="fa-solid fa-triangle-exclamation me-2 fs-3"></i>
        <div class="flex-grow-1">
            <strong><?= gettext('Email is disabled') ?></strong>
            <div class="text-secondary"><?= gettext('Password reset emails and new-account welcome emails will not be sent until email is configured. Users will not receive credentials automatically.') ?></div>
        </div>
        <a href="<?= SystemURLs::getRootPath() ?>/admin/email" class="btn btn-warning ms-3">
            <i class="fa-solid fa-envelope me-1"></i><?= gettext('Set Up Email') ?>
        </a>
    </div>
    <?php } ?>
    <!-- Stat Cards Row -->
<div class="row mb-3">
    <div class="col-6 col-lg-3">
        <div class="card card-sm">
            <div class="card-body">
                <div class="row align-items-center">
                    <div class="col-auto">
                        <span class="bg-info text-white avatar rounded-circle">
                            <i class="fa-solid fa-users icon"></i>
                        </span>
                    </div>
                    <div class="col">
                        <div class="fw-medium"><?= $userStats['total'] ?></div>
                        <div class="text-body-secondary"><?= gettext('Total Users') ?></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card card-sm">
            <div class="card-body">
                <div class="row align-items-center">
                    <div class="col-auto">
                        <span class="bg-success text-white avatar rounded-circle">
                            <i class="fa-solid fa-user-check icon"></i>
                        </span>
                    </div>
                    <div class="col">
                        <div class="fw-medium"><?= $userStats['active'] ?></div>
                        <div class="text-body-secondary"><?= gettext('Active Users') ?></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card card-sm">
            <div class="card-body">
                <div class="row align-items-center">
                    <div class="col-auto">
                        <span class="bg-warning text-white avatar rounded-circle">
                            <i class="fa-solid fa-lock icon"></i>
                        </span>
                    </div>
                    <div class="col">
                        <div class="fw-medium"><?= $userStats['locked'] ?></div>
                        <div class="text-body-secondary"><?= gettext('Locked Users') ?></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card card-sm">
            <div class="card-body">
                <div class="row align-items-center">
                    <div class="col-auto">
                        <span class="bg-primary text-white avatar rounded-circle">
                            <i class="fa-solid fa-shield-halved icon"></i>
                        </span>
                    </div>
                    <div class="col">
                        <div class="fw-medium"><?= $userStats['twoFactor'] ?></div>
                        <div class="text-body-secondary"><?= gettext('2FA Enabled') ?></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php require __DIR__ . '/partials/owner-card.php'; ?>

<div class="card">
    <div class="card-header d-flex align-items-center">
        <h3 class="card-title"><i class="fa-solid fa-list me-2"></i><?= gettext('Users') ?></h3>
        <div class="card-tools ms-auto">
            <span class="badge bg-info text-white"><?= count($rsUsers) ?> <?= gettext('total') ?></span>
        </div>
    </div>
    <?php if ($filterLabel !== null): ?>
    <div class="card-body border-bottom py-2" data-cy="role-filter">
        <?= sprintf(gettext('Showing: %s'), '<strong>' . InputUtils::escapeHTML($filterLabel) . '</strong>') ?>
        <a class="ms-2" href="<?= SystemURLs::getRootPath() ?>/admin/system/users"><?= gettext('Show all users') ?></a>
    </div>
    <?php endif; ?>
    <div class="card-body overflow-visible">
        <table class="table table-hover w-100" id="user-listing-table" data-csrf-token="<?= InputUtils::escapeAttribute(CSRFUtils::generateToken()) ?>">
                <thead>
                    <tr>
                        <th data-priority="1"><?= gettext('Name') ?></th>
                        <th><?= gettext('Login Name') ?></th>
                        <th data-priority="3"><?= gettext('Roles') ?></th>
                        <th class="text-center"><?= gettext('Last Login') ?></th>
                        <th class="text-center"><?= gettext('Failed Logins') ?></th>
                        <th class="text-center"><?= gettext('Status') ?></th>
                        <th class="text-center">2FA</th>
                        <th class="text-center no-export w-1" data-priority="2"><?= gettext('Actions') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rsUsers as $user) { $ownerProtected = OwnerService::protectedReason($user, AuthenticationManager::getCurrentUser()) !== null; ?>
                        <tr>
                            <td>
                                <a href="<?= SystemURLs::getRootPath() ?>/admin/system/users/<?= (int) $user->getId() ?>"><?= InputUtils::escapeHTML($user->getPerson()->getFullName()) ?></a>
                            </td>
                            <td>
                                <code><?= InputUtils::escapeHTML($user->getUserName()) ?></code>
                            </td>
                            <td data-cy="user-roles">
                                <?php $userRoles = $rolesByUser[(int) $user->getId()] ?? []; $legacy = isset($legacyLogins[(int) $user->getId()]); ?>
                                <?php if ($user->getIsOwner()): ?>
                                <span class="badge bg-primary text-white" data-cy="owner-badge"><i class="fa-solid fa-crown me-1"></i><?= gettext('Owner') ?></span>
                                <?php endif; ?>
                                <?php foreach ($userRoles as $roleKey): ?>
                                <span class="badge <?= $roles[$roleKey]['disabled'] ? 'bg-secondary-lt text-secondary' : 'bg-azure-lt text-azure' ?>"><?= InputUtils::escapeHTML($roles[$roleKey]['disabled'] ? sprintf(gettext('%s (disabled)'), $roles[$roleKey]['name']) : $roles[$roleKey]['name']) ?></span>
                                <?php endforeach; ?>
                                <?php if ($legacy): ?>
                                <span class="badge bg-warning-lt text-warning" title="<?= InputUtils::escapeAttribute(gettext('Some access comes from permission switches set before roles.')) ?>"><?= $user->getAdmin() ? gettext('Legacy Administrator') : gettext('Legacy permissions') ?></span>
                                <?php endif; ?>
                                <?php if ($userRoles === [] && !$legacy && !$user->getIsOwner()): ?>
                                <span class="text-body-secondary" title="<?= InputUtils::escapeAttribute(gettext('No role. Can view people and families, and change nothing.')) ?>"><?= gettext('View only') ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="text-center"><?= (int) $user->getLoginCount() === 0 ? '<span class="text-body-secondary">' . gettext('Never') . '</span>' : $user->getLastLogin(SystemConfig::getValue('sDateTimeFormat')) ?></td>
                            <td class="text-center">
                                <?php if ($user->getFailedLogins() > 0) { ?>
                                    <span class="badge text-white <?= $user->isLocked() ? 'bg-danger' : 'bg-warning' ?>"><?= $user->getFailedLogins() ?></span>
                                <?php } else { ?>
                                    <span class="text-body-secondary">—</span>
                                <?php } ?>
                            </td>
                            <td class="text-center">
                                <?php $locked = $user->isLocked(); $mustChange = $user->getNeedPasswordChange(); $signInBlockedLabel = $user->getSignInBlockedLabel(); ?>
                                <?php if ($signInBlockedLabel !== null): ?>
                                    <span class="badge rounded-pill bg-secondary text-white me-1" data-cy="sign-in-blocked-badge" data-sign-in-blocked="<?= InputUtils::escapeAttribute($user->getSignInBlockedReason()) ?>" title="<?= InputUtils::escapeAttribute(gettext('The linked person may not sign in, so this account cannot sign in')) ?>"><i class="fa-solid fa-user-slash me-1"></i><?= InputUtils::escapeHTML($signInBlockedLabel) ?></span>
                                <?php endif; ?>
                                <?php if ($locked): ?>
                                    <span class="badge rounded-pill bg-danger text-white me-1" title="<?= InputUtils::escapeAttribute(gettext('Account locked due to too many failed login attempts')) ?>"><i class="fa-solid fa-lock me-1"></i><?= gettext('Locked') ?></span>
                                <?php endif; ?>
                                <?php if ($mustChange): ?>
                                    <span class="badge rounded-pill bg-warning text-white" title="<?= InputUtils::escapeAttribute(gettext('User must change their password at next login')) ?>"><i class="fa-solid fa-key me-1"></i><?= gettext('Must change password') ?></span>
                                <?php endif; ?>
                                <?php if (!$locked && !$mustChange && $signInBlockedLabel === null): ?>
                                    <span class="text-body-secondary">—</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-center">
                                <?php if ($user->is2FactorAuthEnabled()) { ?>
                                    <span class="badge rounded-pill bg-success text-white"><i class="fa-solid fa-circle-check me-1"></i><?= gettext('Enabled') ?></span>
                                <?php } elseif ($user->getTwoFactorAuthRequired()) { ?>
                                    <span class="badge rounded-pill bg-warning text-white" data-cy="two-factor-required-badge" title="<?= InputUtils::escapeAttribute(gettext('This user must set up 2FA')) ?>"><i class="fa-solid fa-triangle-exclamation me-1"></i><?= gettext('Required') ?></span>
                                <?php } else { ?>
                                    <span class="badge rounded-pill bg-danger text-white"><i class="fa-solid fa-circle-xmark me-1"></i><?= gettext('Disabled') ?></span>
                                <?php } ?>
                            </td>
                            <td class="w-1">
                                <div class="dropdown">
                                    <button class="btn btn-sm btn-ghost-secondary" type="button" data-bs-toggle="dropdown" data-bs-display="static" aria-expanded="false">
                                        <i class="fa-solid fa-ellipsis-vertical"></i>
                                    </button>
                                    <div class="dropdown-menu dropdown-menu-end">
                                        <?php if (!$ownerProtected) { ?>
                                        <a class="dropdown-item" href="<?= SystemURLs::getRootPath() ?>/admin/system/users/<?= $user->getId() ?>/edit">
                                            <i class="fa-solid fa-pencil me-2"></i><?= gettext('Edit User') ?>
                                        </a>
                                        <?php } ?>
                                        <a class="dropdown-item" href="<?= SystemURLs::getRootPath() ?>/admin/system/users/<?= (int) $user->getId() ?>">
                                            <i class="fa-solid fa-eye me-2"></i><?= gettext('View Details') ?>
                                        </a>
                                        <?php if ($user->getPerson() !== null) { ?>
                                        <a class="dropdown-item" href="<?= Person::getViewURIForId($user->getId()) ?>">
                                            <i class="fa-solid fa-user me-2"></i><?= gettext('View Person') ?>
                                        </a>
                                        <?php if ((int) $user->getPerson()->getFamId() > 0) { ?>
                                        <a class="dropdown-item" href="<?= Family::getFamilyViewURIForId((int) $user->getPerson()->getFamId()) ?>">
                                            <i class="fa-solid fa-users me-2"></i><?= gettext('View Family') ?>
                                        </a>
                                        <?php } ?>
                                        <?php } ?>
                                        <div class="dropdown-divider"></div>
                                        <?php if (!$ownerProtected) { ?>
                                        <a class="dropdown-item" href="<?= SystemURLs::getRootPath() ?>/admin/system/user/<?= $user->getId() ?>/changePassword">
                                            <i class="fa-solid fa-wrench me-2"></i><?= gettext('Change Password') ?>
                                        </a>
                                        <?php } ?>
                                        <?php if (!$ownerProtected && $bEmailEnabled && $user->getId() != AuthenticationManager::getCurrentUser()->getId() && !empty($user->getEmail())) { ?>
                                            <a class="dropdown-item js-reset-user-password" href="#" data-user_id="<?= (int) $user->getId() ?>" data-user_name="<?= InputUtils::escapeAttribute($user->getPerson()->getFullName()) ?>">
                                                <i class="fa-solid fa-paper-plane me-2"></i><?= gettext('Reset Password via Email') ?>
                                            </a>
                                        <?php } ?>
                                        <?php if ($user->getFailedLogins() > 0) { ?>
                                            <a class="dropdown-item js-reset-login-count" href="#" data-user_id="<?= (int) $user->getId() ?>" data-user_name="<?= InputUtils::escapeAttribute($user->getPerson()->getFullName()) ?>">
                                                <i class="fa-solid fa-eraser me-2"></i><?= gettext('Reset Failed Logins') ?>
                                            </a>
                                        <?php } ?>
                                        <?php if ($ownerProtected) { ?>
                                        <?php } elseif ($user->getTwoFactorAuthRequired()) { ?>
                                            <a class="dropdown-item js-set-2fa-required" href="#" data-user_id="<?= (int) $user->getId() ?>" data-required="false">
                                                <i class="fa-solid fa-shield me-2"></i><?= gettext('Remove 2FA requirement') ?>
                                            </a>
                                        <?php } else { ?>
                                            <a class="dropdown-item js-set-2fa-required" href="#" data-user_id="<?= (int) $user->getId() ?>" data-required="true">
                                                <i class="fa-solid fa-shield-halved me-2"></i><?= gettext('Require 2FA') ?>
                                            </a>
                                        <?php } ?>
                                        <?php if (!$ownerProtected && $user->is2FactorAuthEnabled()) { ?>
                                            <a class="dropdown-item js-disable-2fa" href="#" data-user_id="<?= (int) $user->getId() ?>" data-user_name="<?= InputUtils::escapeAttribute($user->getPerson()->getFullName()) ?>">
                                                <i class="fa-solid fa-shield-halved me-2"></i><?= gettext('Disable 2FA') ?>
                                            </a>
                                        <?php } ?>
                                        <?php if (!$ownerProtected && $user->getApiKeyPrefix() !== null && $user->getApiKeyPrefix() !== '') { ?>
                                            <a class="dropdown-item js-revoke-api-key" href="#" data-user_id="<?= (int) $user->getId() ?>" data-user_name="<?= InputUtils::escapeAttribute($user->getPerson()->getFullName()) ?>">
                                                <i class="fa-solid fa-ban me-2"></i><?= gettext('Revoke API Key') ?>
                                            </a>
                                        <?php } ?>
                                        <?php if (!$ownerProtected && $user->getId() != AuthenticationManager::getCurrentUser()->getId()) { ?>
                                            <?php if ($user->getSignInBlockedReason() === User::SIGN_IN_BLOCKED_DISABLED) { ?>
                                            <a class="dropdown-item js-enable-sign-in" href="#" data-person_id="<?= (int) $user->getPersonId() ?>" data-user_name="<?= InputUtils::escapeAttribute($user->getPerson()->getFullName()) ?>">
                                                <i class="fa-solid fa-user-check me-2"></i><?= gettext('Enable sign-in') ?>
                                            </a>
                                            <?php } else { ?>
                                            <a class="dropdown-item js-disable-sign-in" href="#" data-person_id="<?= (int) $user->getPersonId() ?>" data-user_name="<?= InputUtils::escapeAttribute($user->getPerson()->getFullName()) ?>">
                                                <i class="fa-solid fa-user-slash me-2"></i><?= gettext('Disable sign-in') ?>
                                            </a>
                                            <?php } ?>
                                            <div class="dropdown-divider"></div>
                                            <a class="dropdown-item text-danger js-delete-user" href="#" data-user_id="<?= (int) $user->getId() ?>" data-user_name="<?= InputUtils::escapeAttribute($user->getPerson()->getFullName()) ?>">
                                                <i class="fa-solid fa-trash me-2"></i><?= gettext('Delete User') ?>
                                            </a>
                                        <?php } ?>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    <?php
                    } ?>
                </tbody>
            </table>
    </div>

</div>
<!-- /.box -->

<script src="<?= SystemURLs::assetVersioned('/skin/js/users.js') ?>"></script>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/admin-user-api-key.min.js') ?>"></script>
</div>
<?php
require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
