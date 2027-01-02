<?php

use ChurchCRM\dto\ChurchMetaData;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\ChurchLogoService;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\view\ChurchLogo;

$sPageTitle = gettext('Sign in');
$sBodyClass = 'page-auth page-login';
require SystemURLs::getDocumentRoot() . '/Include/HeaderNotLoggedIn.php';

?>

<?php
if (isset($_GET['Timeout'])) {
    $loginPageMsg = gettext('You were signed out because you were inactive for a while. Sign in to continue.');
}
?>

<div class="login-container">
  <div class="login-card">

    <!-- Card header: logo + church name -->
    <div class="login-card-header">
      <div class="login-header-logo">
        <?= ChurchLogo::img() ?>
      </div>
      <?php if (!ChurchLogoService::hasCustomLogo()): ?>
      <h2 class="login-header-church-name"><?= InputUtils::escapeHTML(ChurchMetaData::getChurchName()) ?></h2>
      <?php endif; ?>
      <p class="login-header-tagline"><?= gettext('Church management software') ?></p>
    </div>

    <!-- Card body -->
    <div class="login-card-body">

      <div class="login-form-title">
        <h1>
          <i class="fa-solid fa-right-to-bracket" aria-hidden="true"></i>
          <?= gettext('Sign in') ?>
        </h1>
        <p><?= gettext('Enter your username or email and your password to continue.') ?></p>
      </div>

      <!-- Sign In form -->
      <?php if (isset($sErrorText)): ?>
        <div class="alert alert-danger"><?= htmlspecialchars($sErrorText) ?></div>
      <?php endif; ?>
      <?php if (isset($loginPageMsg)): ?>
        <div class="alert alert-warning"><?= htmlspecialchars($loginPageMsg) ?></div>
      <?php endif; ?>

      <form method="post" name="LoginForm" action="<?= $localAuthNextStepURL ?>">
        <div class="mb-3">
          <label for="UserBox" class="form-label"><?= gettext('Username or Email Address') ?></label>
          <input
            type="text"
            id="UserBox"
            name="User"
            class="form-control"
            placeholder="<?= htmlspecialchars(gettext('Enter your username or email'), ENT_QUOTES, 'UTF-8') ?>"
            value="<?= htmlspecialchars($prefilledUserName) ?>"
            autocomplete="<?= !empty($staffPasskeys) ? 'username webauthn' : 'username' ?>"
            required
            autofocus
          >
        </div>

        <div class="mb-3">
          <label for="PasswordBox" class="form-label"><?= gettext('Password') ?></label>
          <input
            type="password"
            id="PasswordBox"
            name="Password"
            class="form-control"
            placeholder="<?= gettext('Enter your password') ?>"
            autocomplete="current-password"
            required
          >
        </div>

        <div class="form-footer">
          <span></span>
          <?php if (SystemConfig::getBooleanValue('bEnableLostPassword') && SystemConfig::isEmailEnabled()): ?>
            <a href="<?= htmlspecialchars($forgotPasswordURL) ?>"><?= gettext('Forgot password?') ?></a>
          <?php endif; ?>
        </div>

        <button type="submit" class="btn-sign-in"><?= gettext('Sign in') ?></button>
      </form>

      <?php if (!empty($staffPasskeys)): ?>
      <div id="staffPasskeySignIn" data-passkey-sign-in<?= empty($staffPasskeyAutofill) ? ' data-no-autofill' : '' ?> data-options-url="<?= InputUtils::escapeAttribute($sRootPath . '/session/passkey/options') ?>" data-msg-unused="<?= InputUtils::escapeAttribute(gettext('No passkey was used. Try again, or sign in with your username and password.')) ?>" data-msg-unavailable="<?= InputUtils::escapeAttribute(gettext('Passkeys cannot be used here.')) ?>" hidden>
        <p class="login-or" aria-hidden="true"><span><?= gettext('or') ?></span></p>
        <button type="button" class="btn-passkey" id="staffPasskeySignInButton">
          <i class="fa-solid fa-key" aria-hidden="true"></i>
          <span><?= gettext('Sign in with a passkey') ?></span>
        </button>
        <p class="login-passkey-error" id="staffPasskeyError" data-passkey-error role="alert"></p>
      </div>
      <form id="staffPasskeyForm" method="post" action="<?= InputUtils::escapeAttribute($sRootPath . '/session/passkey') ?>" hidden>
        <input type="hidden" name="credentialId">
        <input type="hidden" name="clientDataJSON">
        <input type="hidden" name="authenticatorData">
        <input type="hidden" name="signature">
        <input type="hidden" name="userHandle">
      </form>
      <script src="<?= SystemURLs::assetVersioned('/skin/v2/staff-passkeys.min.js') ?>"></script>
      <?php endif; ?>

      <?php require __DIR__ . '/partials/church-contact.php'; ?>

      <?php require __DIR__ . '/partials/back-to-chooser.php'; ?>

    </div><!-- .login-card-body -->
  </div><!-- .login-card -->
</div><!-- .login-container -->

<?php
require SystemURLs::getDocumentRoot() . '/Include/FooterNotLoggedIn.php';
