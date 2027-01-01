<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\dto\ChurchMetaData;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\view\ChurchLogo;

$sPageTitle = gettext("Password Reset");
$sBodyClass = 'page-auth page-login';
require(SystemURLs::getDocumentRoot() ."/Include/HeaderNotLoggedIn.php");
?>


<div class="forgot-password-container">
  <div class="forgot-password-card">
    <!-- Header with Logo and Church Name -->
    <div class="forgot-password-card-logo">
      <?= ChurchLogo::img() ?>
    </div>
    <h2><?= InputUtils::escapeHTML(ChurchMetaData::getChurchName()) ?></h2>
    <p class="login-header-tagline"><?= gettext('Account Recovery') ?></p>

    <!-- Form Title -->
    <h3><i class="fa-solid fa-key me-2"></i><?= gettext('Reset your password') ?></h3>
    <p><?= gettext('Enter your username or email address. A reset link will go to the email address on your account. If you share that email address with someone else, enter your username instead.') ?></p>

    <form id="resetPasswordForm">
      <div class="mb-3">
        <label for="username"><?= gettext('Username or Email Address') ?></label>
        <input 
          id="username" 
          name="username" 
          type="text" 
          placeholder="<?= gettext('Enter your username or email') ?>"
          required 
          autofocus 
          aria-label="<?= gettext('Username or Email Address') ?>"
          autocomplete="username" aria-describedby="username-help">
        <p id="username-help" class="form-text"><?= gettext('Shared email address? Enter your username so the reset link goes to your account.') ?></p>
      </div>

      <button type="button" id="resetPassword" class="btn-reset"><?= gettext('Send Reset Email') ?></button>

      <div class="form-footer">
        <a href="<?= AuthenticationManager::getStaffSignInURL() ?>"><?= gettext('Back to sign-in') ?></a>
      </div>
      <?php require __DIR__ . '/../partials/back-to-chooser.php'; ?>
    </form>
  </div>
</div>
    <script nonce="<?= SystemURLs::getCSPNonce() ?>">
        $(document).ready(function() {
            var init = function() {
                var $btn = $("#resetPassword");
                var $user = $("#username");

                function reset() {
                    var user = $user.val().trim();
                    if (!user) {
                        window.CRM.notify(i18next.t('Enter your username or email'), { type: 'warning', delay: 3000 });
                        return;
                    }

                    $btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i>' + i18next.t('Sending...'));
                    $.ajax({
                        method: 'POST',
                        url: window.CRM.root + '/api/public/user/password-reset',
                        data: JSON.stringify({ userName: user }),
                        contentType: 'application/json; charset=utf-8',
                        dataType: 'json'
                    })
                        .done(function(data) {
                            window.CRM.notify(i18next.t('Check your email for a password reset link'), { type: 'success', delay: 3000 });
                            setTimeout(function() { window.location.href = window.CRM.root + '/'; }, 3100);
                        })
                        .fail(function(jqXHR) {
                            var msg = i18next.t('Sorry, we are unable to process your request at this point in time.');
                            if (jqXHR.responseJSON && jqXHR.responseJSON.message) {
                                msg = jqXHR.responseJSON.message;
                            }
                            window.CRM.notify(msg, { type: 'danger', delay: 5000 });
                            $btn.prop('disabled', false).text(i18next.t('Send Reset Email'));
                        });
                }

                $btn.on('click', reset);
                $user.on('keydown', function(e) {
                    if (e.which === 13 || e.key === 'Enter') {
                        e.preventDefault();
                        reset();
                    }
                });
            };

            if (window.CRM && typeof window.CRM.onLocalesReady === 'function') {
                window.CRM.onLocalesReady(init);
            } else {
                init();
            }
        });
    </script>
<?php
require(SystemURLs::getDocumentRoot() ."/Include/FooterNotLoggedIn.php");
