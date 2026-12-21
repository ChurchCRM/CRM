<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InputUtils;

$sPageTitle = $user->getFullName() . ' - ' . gettext("Two-Factor Authentication");
require SystemURLs::getDocumentRoot() . '/Include/Header.php';
?>
<?php if (!empty($staffPasskeysEnabled) || !empty($staffPasskeys)): ?>
<div class="card mb-3" id="staff-passkeys"
     data-passkey-manage
     data-options-url="<?= InputUtils::escapeAttribute($sRootPath . '/api/user/current/passkeys/options') ?>"
     data-add-url="<?= InputUtils::escapeAttribute($sRootPath . '/api/user/current/passkeys') ?>"
     data-confirm-url="<?= InputUtils::escapeAttribute($sRootPath . '/api/user/current/passkeys/confirm') ?>"
     data-csrf-token="<?= InputUtils::escapeAttribute($csrfToken) ?>"
     data-needs-password="<?= !empty($staffPasskeyNeedsPassword) ? '1' : '0' ?>"
     data-msg-add-fail="<?= InputUtils::escapeAttribute(gettext('The passkey could not be added. Please try again.')) ?>"
     data-msg-none="<?= InputUtils::escapeAttribute(gettext('No passkey was added.')) ?>"
     data-msg-exists="<?= InputUtils::escapeAttribute(gettext('This device already has a passkey for you.')) ?>"
     data-msg-browser="<?= InputUtils::escapeAttribute(gettext('This browser cannot make passkeys.')) ?>"
     data-msg-password="<?= InputUtils::escapeAttribute(gettext('Enter your password to add or remove a passkey.')) ?>"
     data-msg-removed="<?= InputUtils::escapeAttribute(gettext('The passkey was removed.')) ?>">
    <div class="card-header">
        <h3 class="card-title mb-0"><?= gettext('Passkeys') ?></h3>
    </div>
    <div class="card-body">
        <p class="text-secondary"><?= gettext('Sign in with Windows Hello, Face ID, Touch ID, or a passkey saved in your password manager. Your username, password and authenticator app stay available.') ?></p>
        <?php if (!empty($staffPasskeyProblem)): ?>
            <div class="alert alert-warning" id="staff-passkey-problem" role="alert"><?= InputUtils::escapeHTML($staffPasskeyProblem) ?></div>
        <?php endif; ?>
        <p class="text-danger" id="staff-passkey-error" data-passkey-error role="alert"></p>
        <?php if ($staffPasskeys === []): ?>
            <p id="staff-passkeys-empty" class="text-secondary mb-3"><?= gettext('No passkeys yet.') ?></p>
        <?php else: ?>
            <ul class="list-group mb-3" id="staff-passkeys-list">
                <?php foreach ($staffPasskeys as $passkey): ?>
                    <li class="list-group-item d-flex flex-wrap align-items-center justify-content-between gap-2" data-staff-passkey-row data-passkey-id="<?= (int) $passkey['id'] ?>">
                        <span>
                            <span class="fw-semibold"><?= InputUtils::escapeHTML($passkey['label'] !== '' ? $passkey['label'] : gettext('Passkey')) ?></span>
                            <span class="text-secondary small d-block"><?= InputUtils::escapeHTML(sprintf(gettext('Added %s'), $passkey['addedAt'])) ?></span>
                        </span>
                        <button type="button" class="btn btn-outline-danger btn-sm" data-passkey-remove data-remove-url="<?= InputUtils::escapeAttribute($sRootPath . '/api/user/current/passkeys/' . (int) $passkey['id']) ?>"><?= gettext('Remove') ?></button>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php if (!empty($staffPasskeyNeedsPassword)): ?>
            <form id="staff-passkey-confirm" class="row g-2 align-items-end mb-3" data-passkey-confirm>
                <div class="col-12 col-md-6">
                    <label class="form-label" for="staffPasskeyPassword"><?= gettext('Password') ?></label>
                    <input class="form-control" type="password" id="staffPasskeyPassword" name="password" autocomplete="current-password" required>
                </div>
                <div class="col-12 col-md-auto">
                    <button type="submit" class="btn btn-outline-primary" id="staff-passkey-confirm-button"><?= gettext('Continue') ?></button>
                </div>
            </form>
        <?php endif; ?>
        <?php if (!empty($staffPasskeyCanAdd)): ?>
            <button type="button" class="btn btn-primary" id="staff-passkey-add" data-passkey-create>
                <i class="fa-solid fa-key me-2" aria-hidden="true"></i><?= gettext('Add a passkey') ?>
            </button>
        <?php endif; ?>
    </div>
</div>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/staff-passkeys.min.js') ?>"></script>
<?php endif; ?>
<div id="two-factor-enrollment-app"></div>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/two-factor-enrollment.min.js') ?>"></script>
<?php
require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
