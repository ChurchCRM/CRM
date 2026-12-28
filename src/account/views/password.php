<?php

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\view\ChurchLogo;

$sPageTitle = gettext('Change Password') . ': ' . $user->getFullName();
if ($isForced) {
    $sBodyClass = 'page-auth page-login';
    require SystemURLs::getDocumentRoot() . '/Include/HeaderNotLoggedIn.php';
} else {
    require SystemURLs::getDocumentRoot() . '/Include/Header.php';
}
?>

<?php if ($isForced): ?>
<div class="login-container">
    <div class="login-card">
        <!-- Card header: logo -->
        <div class="login-card-header">
            <div class="login-header-logo">
                <?= ChurchLogo::img() ?>
            </div>
        </div>

        <!-- Card body: heading + form -->
        <div class="login-card-body">
            <div class="login-form-title">
                <h1><i class="fa-solid fa-key"></i><?= gettext('Password Change Required') ?></h1>
                <p><?= gettext('You must set a new password before continuing.') ?></p>
            </div>

            <form method="post" action="<?= SystemURLs::getRootPath() ?>/account/password" id="passwordChangeForm">
                <?= CSRFUtils::getTokenInputField('user_change_password') ?>

                <div class="mb-3">
                    <label for="OldPassword"><?= gettext('Current Password') ?>:</label>
                    <input type="password" name="OldPassword" id="OldPassword" class="form-control" placeholder="<?= gettext('Enter your current password') ?>" autocomplete="current-password" aria-describedby="OldPasswordHelp" autofocus>
                    <div id="OldPasswordHelp" class="form-text"><?= gettext('This is the password you used to sign in.') ?></div>
                    <?php if (!empty($sOldPasswordError ?? '')): ?>
                        <span class="text-danger"><?= $sOldPasswordError ?></span>
                    <?php endif; ?>
                </div>

                <div class="mb-3">
                    <label for="NewPassword1"><?= gettext('New Password') ?>:</label>
                    <input type="password" name="NewPassword1" id="NewPassword1" class="form-control" placeholder="<?= gettext('Enter your new password') ?>" autocomplete="new-password" aria-describedby="PasswordRules">
                </div>
                <div class="mb-3" id="PasswordStrengthContainer" data-min-length="<?= InputUtils::escapeAttribute((string) SystemConfig::getIntValue('iMinPasswordLength')) ?>" hidden>
                    <span><?= gettext('Password strength') ?>: <span id="PasswordStrengthLabel" aria-live="polite"></span></span>
                    <div class="progress mt-1">
                        <div class="progress-bar" id="PasswordStrengthBar" role="progressbar" aria-label="<?= gettext('Password strength') ?>" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"></div>
                    </div>
                    <small id="PasswordStrengthHint" class="text-body-secondary" aria-live="polite"></small>
                </div>

                <div class="mb-3">
                    <label for="NewPassword2"><?= gettext('Confirm New Password') ?>:</label>
                    <input type="password" name="NewPassword2" id="NewPassword2" class="form-control" placeholder="<?= gettext('Confirm your new password') ?>" autocomplete="new-password">
                    <span id="NewPasswordError" class="text-danger"><?= $sNewPasswordError ?? '' ?></span>
                </div>

                <p id="PasswordRules" class="text-body-secondary small mb-3"><?= InputUtils::escapeHTML(User::getPasswordRules(true)) ?></p>

                <button type="submit" name="Submit" class="btn-sign-in"><?= gettext('Set New Password') ?></button>
            </form>
        </div>
    </div>
</div>
<?php else: ?>
<div class="row">
    <!-- left column -->
    <div class="col-md-8">
        <!-- general form elements -->
        <div class="card">
            <div class="card-header d-block">
                <?= gettext('Enter your current password, then your new password twice.') ?>
                <span id="PasswordRules"><?= InputUtils::escapeHTML(User::getPasswordRules(true)) ?></span>
            </div>
            <!-- form start -->
            <form method="post" action="<?= SystemURLs::getRootPath() ?>/account/password" id="passwordChangeForm">
                <?= CSRFUtils::getTokenInputField('user_change_password') ?>
                <div class="card-body">
                    <div class="mb-3">
                        <label for="OldPassword"><?= gettext('Current Password') ?>:</label>
                        <input type="password" name="OldPassword" id="OldPassword" class="form-control" autocomplete="current-password" autofocus><span id="oldPasswordError" class="text-danger"><?= $sOldPasswordError ?? '' ?></span>
                    </div>
                    <div class="mb-3">
                            <label for="NewPassword1"><?= gettext('New Password') ?>:</label>
                        <input type="password" name="NewPassword1" id="NewPassword1" class="form-control" autocomplete="new-password" aria-describedby="PasswordRules">
                    </div>
                    <div class="mb-3" id="PasswordStrengthContainer" data-min-length="<?= InputUtils::escapeAttribute((string) SystemConfig::getIntValue('iMinPasswordLength')) ?>" hidden>
                        <span><?= gettext('Password strength') ?>: <span id="PasswordStrengthLabel" aria-live="polite"></span></span>
                        <div class="progress mt-1">
                            <div class="progress-bar" id="PasswordStrengthBar" role="progressbar" aria-label="<?= gettext('Password strength') ?>" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"></div>
                        </div>
                        <small id="PasswordStrengthHint" class="text-body-secondary" aria-live="polite"></small>
                    </div>
                    <div class="mb-3">
                        <label for="NewPassword2"><?= gettext('Confirm New Password') ?>:</label>
                        <input type="password" name="NewPassword2" id="NewPassword2" class="form-control" autocomplete="new-password"><span id="NewPasswordError" class="text-danger"><?= $sNewPasswordError ?? '' ?></span>
                    </div>
                </div>

                <div class="card-footer">
                    <input type="submit" class="btn btn-primary" name="Submit" value="<?= gettext('Save') ?>">
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>
<script src="<?= SystemURLs::assetVersioned('/skin/js/PasswordChange.js') ?>"></script>
<?php
if ($isForced) {
    require SystemURLs::getDocumentRoot() . '/Include/FooterNotLoggedIn.php';
} else {
    require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
}
