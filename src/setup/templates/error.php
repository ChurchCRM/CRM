<?php

use ChurchCRM\Utils\InputUtils;

// Setup error page — uses the setup layout without loading setup.min.js.
$rootPath = $GLOBALS['CHURCHCRM_SETUP_ROOT_PATH'] ?? '';
$statusCode = (int) ($statusCode ?? 500);
$title = (string) ($errorTitle ?? gettext('Something went wrong'));
$message = (string) ($errorMessage ?? gettext('ChurchCRM setup could not finish this request.'));
$requestedPath = is_string($requestedPath ?? null) ? $requestedPath : '';
$loadSetupScript = false;
$sPageTitle = InputUtils::escapeHTML($title);

require_once __DIR__ . '/header.php';
?>

<div class="setup-container">
    <div class="setup-hero">
        <img src="<?= InputUtils::escapeAttribute($rootPath . '/Images/churchcrm-logo-ink-blue.svg') ?>" alt="ChurchCRM" class="setup-logo">
        <h1 class="setup-title"><?= InputUtils::escapeHTML($title) ?></h1>
        <p class="setup-lead"><?= InputUtils::escapeHTML($message) ?></p>
    </div>

    <div class="card setup-card">
        <div class="card-body">
            <div class="alert alert-warning mb-3" role="alert">
                <i class="fa-solid fa-triangle-exclamation me-2" aria-hidden="true"></i>
                <?= InputUtils::escapeHTML(gettext('Go back to the setup wizard to continue installing ChurchCRM.')) ?>
                <span class="badge bg-secondary-lt text-secondary ms-2"><?= $statusCode ?></span>
            </div>
            <?php if ($requestedPath !== ''): ?>
                <p class="text-body-secondary small mb-3">
                    <strong><?= InputUtils::escapeHTML(gettext('Requested:')) ?></strong>
                    <code class="text-break"><?= InputUtils::escapeHTML($requestedPath) ?></code>
                </p>
            <?php endif; ?>
            <a href="<?= InputUtils::escapeAttribute($rootPath . '/setup/') ?>" class="btn btn-primary">
                <i class="fa-solid fa-arrow-left me-2" aria-hidden="true"></i><?= InputUtils::escapeHTML(gettext('Back to Setup')) ?>
            </a>
        </div>
    </div>
</div>

</body>
</html>
