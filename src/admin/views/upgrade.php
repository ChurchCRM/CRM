<?php

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';
?>
<div id="upgradeSettingsPanel" class="mb-3"></div>
<?php if ($isContainerInstall ?? false): ?>
<div class="card" id="container-update-card">
    <div class="card-body">
        <div class="empty">
            <div class="empty-icon"><i class="fa-brands fa-docker text-info"></i></div>
            <p class="empty-title h3"><?= gettext('Update by pulling the new image') ?></p>
            <p class="empty-subtitle text-secondary">
                <?= sprintf(gettext('This installation runs in a container (installed %s, latest %s). An in-app update would be lost when the container is replaced while the database stays upgraded, locking you out.'), InputUtils::escapeHTML($currentVersion), InputUtils::escapeHTML((string) ($latestGitHubVersion ?? gettext('Unknown')))) ?>
            </p>
            <ol class="text-start text-secondary">
                <li><?= gettext('Back up your database and uploaded files.') ?></li>
                <li><?= gettext('If your .env file sets CHURCHCRM_VERSION, change it to the new release.') ?></li>
                <li><?= gettext('Run "docker compose pull" to get the latest image.') ?></li>
                <li><?= gettext('Run "docker compose up -d" to replace the container.') ?></li>
            </ol>
            <a class="btn btn-primary" href="https://github.com/ChurchCRM/CRM/releases/latest" target="_blank" rel="noopener"><?= gettext('Release Notes') ?></a>
        </div>
    </div>
</div>
<?php
require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
return;
endif;
?>
<?php

// Integrity data — files are plain strings (filenames), not objects
$failingFiles = $integrityCheckData['files'] ?? [];
$orphanedCount = count($integrityCheckData['orphanedFiles'] ?? []);

?>

<div class="row">
    <div class="col-12">
        <!-- Version Information -->
        <div class="card mb-3">
            <div class="card-body py-3">
                <div class="d-flex flex-wrap align-items-center gap-3">
                    <div class="d-flex align-items-center gap-2">
                        <span class="text-secondary"><?= gettext('Installed') ?></span>
                        <span class="badge bg-primary-lt fs-5"><?= InputUtils::escapeHTML($currentVersion) ?></span>
                    </div>
                    <?php if ($latestGitHubVersion !== null): ?>
                        <i class="fa fa-arrow-right text-secondary"></i>
                        <div class="d-flex align-items-center gap-2">
                            <span class="text-secondary"><?= gettext('Latest') ?></span>
                            <?php if ($isUpdateAvailable): ?>
                                <span class="badge bg-success-lt fs-5"><?= InputUtils::escapeHTML($latestGitHubVersion) ?></span>
                                <span class="badge bg-success"><?= gettext('Update Available') ?></span>
                            <?php elseif (isset($isAheadOfStable) && $isAheadOfStable): ?>
                                <span class="badge bg-primary-lt fs-5"><?= InputUtils::escapeHTML($latestGitHubVersion) ?></span>
                                <span class="badge bg-warning-lt text-warning"><?= gettext('Running Pre-release') ?></span>
                            <?php else: ?>
                                <span class="badge bg-primary-lt fs-5"><?= InputUtils::escapeHTML($latestGitHubVersion) ?></span>
                                <span class="badge bg-success-lt text-success"><?= gettext('Up to Date') ?></span>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <span class="badge bg-secondary-lt"><?= gettext('Latest version unknown') ?></span>
                    <?php endif; ?>
                    <div class="ms-auto d-flex align-items-center gap-2">
                        <?php if (!$isUpdateAvailable && $latestGitHubVersion !== null): ?>
                        <button type="button" class="btn btn-outline-warning btn-sm" id="forceReinstallCurrent">
                            <i class="fa fa-arrow-rotate-right me-1"></i><?= gettext('Force Re-install') ?>
                        </button>
                        <?php endif; ?>
                        <button type="button" class="btn btn-ghost-primary btn-sm" id="refreshFromGitHub">
                            <i class="fa fa-arrows-rotate me-1"></i><?= gettext('Refresh') ?>
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Upgrade Wizard -->
        <div class="card" id="upgrade-wizard-card">
            <div class="card-header">
                <h3 class="card-title mb-0">
                    <i class="fa fa-arrow-up-right-dots me-2"></i><?= gettext('System Upgrade Wizard') ?>
                </h3>
            </div>
            <div class="card-body p-0">
                <div id="upgrade-stepper" class="bs-stepper">
                    <div class="bs-stepper-header" role="tablist">
                        <div class="step<?= $hasWarnings ? ' warning-step' : ' ok-step' ?>" data-target="#step-warnings">
                            <button type="button" class="step-trigger" role="tab" aria-controls="step-warnings" id="step-warnings-trigger">
                                <span class="bs-stepper-circle">
                                    <?php if ($hasWarnings): ?>
                                        <i class="fa fa-triangle-exclamation"></i>
                                    <?php else: ?>
                                        <i class="fa fa-circle-check"></i>
                                    <?php endif; ?>
                                </span>
                                <span class="bs-stepper-label"><?= gettext('Pre-flight') ?></span>
                            </button>
                        </div>
                        <div class="line"></div>
                        <div class="step" data-target="#step-backup">
                            <button type="button" class="step-trigger" role="tab" aria-controls="step-backup" id="step-backup-trigger">
                                <span class="bs-stepper-circle"><i class="fa fa-database"></i></span>
                                <span class="bs-stepper-label"><?= gettext('Backup') ?></span>
                            </button>
                        </div>
                        <div class="line"></div>
                        <div class="step" data-target="#step-whats-new">
                            <button type="button" class="step-trigger" role="tab" aria-controls="step-whats-new" id="step-whats-new-trigger">
                                <span class="bs-stepper-circle"><i class="fa fa-newspaper"></i></span>
                                <span class="bs-stepper-label"><?= gettext("What's New") ?></span>
                            </button>
                        </div>
                        <div class="line"></div>
                        <div class="step" data-target="#step-apply">
                            <button type="button" class="step-trigger" role="tab" aria-controls="step-apply" id="step-apply-trigger">
                                <span class="bs-stepper-circle"><i class="fa fa-cloud-arrow-down"></i></span>
                                <span class="bs-stepper-label"><?= gettext('Download & Apply') ?></span>
                            </button>
                        </div>
                        <div class="line"></div>
                        <div class="step" data-target="#step-complete">
                            <button type="button" class="step-trigger" role="tab" aria-controls="step-complete" id="step-complete-trigger">
                                <span class="bs-stepper-circle"><i class="fa fa-check"></i></span>
                                <span class="bs-stepper-label"><?= gettext('Complete') ?></span>
                            </button>
                        </div>
                    </div>

                    <div class="bs-stepper-content">
                        <!-- Step 1: Pre-flight Checks -->
                        <div id="step-warnings" class="content p-4" role="tabpanel" aria-labelledby="step-warnings-trigger">
                            <?php if ($integrityCheckFailed): ?>
                                <div class="alert alert-warning mb-3">
                                    <div class="d-flex align-items-center">
                                        <i class="fa fa-circle-exclamation fa-lg me-2"></i>
                                        <div class="flex-fill">
                                            <strong><?= gettext('Signature Mismatch') ?></strong>
                                            <span class="badge bg-warning-lt text-warning ms-1"><?= count($failingFiles) ?></span>
                                            — <?= gettext("Modified files will be reverted to the official version.") ?>
                                            <div class="text-secondary mt-1 small">
                                                <i class="fa fa-lightbulb me-1"></i><?= gettext("Back up modified files before upgrading if you want to keep your changes.") ?>
                                            </div>
                                        </div>
                                        <button type="button" class="btn btn-outline-warning btn-sm ms-3 text-nowrap" id="forceReinstall">
                                            <i class="fa fa-arrow-rotate-right me-1"></i><?= gettext('Force Re-install') ?>
                                        </button>
                                    </div>
                                </div>

                                <?php if (count($failingFiles) > 0): ?>
                                    <div class="mb-3">
                                        <a href="#collapseModifiedFiles" data-bs-toggle="collapse" class="text-warning text-decoration-none fw-medium">
                                            <i class="fa fa-pen-to-square me-1"></i><?= gettext('Affected Files') ?> (<?= count($failingFiles) ?>)
                                            <i class="fa fa-chevron-down ms-1 small"></i>
                                        </a>
                                    </div>
                                    <div id="collapseModifiedFiles" class="collapse mb-3">
                                        <div class="table-responsive admin-scroll-300">
                                            <table class="table table-sm table-vcenter mb-0">
                                                <tbody>
                                                    <?php foreach ($failingFiles as $file): ?>
                                                        <tr><td><code class="small"><?= InputUtils::escapeHTML($file) ?></code></td></tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                <?php endif; ?>
                            <?php endif; ?>

                            <?php if ($orphanedCount > 0): ?>
                                <div class="alert alert-danger mb-3">
                                    <div class="d-flex align-items-center justify-content-between">
                                        <div>
                                            <i class="fa fa-triangle-exclamation me-1"></i>
                                            <strong><?= gettext('Orphaned Files') ?></strong>
                                            <span class="badge bg-danger-lt text-danger ms-1"><?= $orphanedCount ?></span>
                                            — <?= gettext("Files not part of the official release were found on your server.") ?>
                                        </div>
                                        <a href="<?= SystemURLs::getRootPath() ?>/admin/system/orphaned-files" class="btn btn-outline-danger btn-sm ms-3 text-nowrap">
                                            <i class="fa fa-arrow-up-right-from-square me-1"></i><?= gettext('Review & Delete') ?>
                                        </a>
                                    </div>
                                </div>
                            <?php endif; ?>

                            <?php foreach ($prerequisiteWarnings as $check): ?>
                                <div class="alert alert-warning mb-3">
                                    <i class="fa fa-triangle-exclamation me-1"></i>
                                    <strong><?= InputUtils::escapeHTML($check->getName()) ?></strong>
                                    — <?= InputUtils::escapeHTML($check->getWarningMessage() ?? $check->getStatusText()) ?>
                                    <a href="<?= InputUtils::escapeAttribute($check->getWikiLink()) ?>" class="alert-link" target="_blank" rel="noopener noreferrer"><?= gettext('Learn more') ?></a>
                                </div>
                            <?php endforeach; ?>

                            <?php if (!$hasWarnings): ?>
                                <div class="alert alert-success mb-3">
                                    <div class="d-flex align-items-center">
                                        <i class="fa fa-circle-check fa-lg me-2"></i>
                                        <div>
                                            <strong><?= gettext('All Checks Passed') ?></strong>
                                            — <?= gettext('No issues found. You may proceed with the upgrade.') ?>
                                        </div>
                                    </div>
                                </div>
                            <?php endif; ?>

                            <button class="btn btn-primary" id="acceptWarnings">
                                <?= gettext('Continue') ?> <i class="fa fa-arrow-right ms-1"></i>
                            </button>
                        </div>

                        <!-- Step 2: Database Backup -->
                        <div id="step-backup" class="content p-4" role="tabpanel" aria-labelledby="step-backup-trigger">
                            <p class="text-secondary mb-3"><?= gettext('Create a database backup before applying the update. This is strongly recommended.') ?></p>

                            <div id="backupStatus"></div>
                            <div id="resultFiles" class="mb-3"></div>

                            <div class="d-flex flex-wrap gap-2" id="backupActions">
                                <button class="btn btn-primary" id="doBackup">
                                    <i class="fa fa-database me-1"></i><?= gettext('Create Backup') ?>
                                </button>
                                <button class="btn btn-ghost-secondary" id="skipBackup">
                                    <?= gettext('Skip, Continue Without Backup') ?> <i class="fa fa-arrow-right ms-1"></i>
                                </button>
                                <button class="btn btn-primary d-none" id="backup-next">
                                    <?= gettext('Continue') ?> <i class="fa fa-arrow-right ms-1"></i>
                                </button>
                            </div>
                        </div>

                        <!-- Step 3: What's New -->
                        <div id="step-whats-new" class="content p-4" role="tabpanel" aria-labelledby="step-whats-new-trigger">
                            <div id="whatsNewLoading" class="text-center py-4">
                                <span class="spinner-border spinner-border-sm me-2"></span><?= gettext('Loading release information...') ?>
                            </div>

                            <div id="whatsNewContent" class="d-none">
                                <!-- Advanced: install a specific version (collapsed by default, JS hides entirely when not applicable) -->
                                <div class="mb-3 d-none" id="advancedVersionPanel">
                                    <a href="#advancedVersionCollapse" class="collapse-toggle d-inline-flex align-items-center gap-1 text-warning text-decoration-none small fw-medium"
                                        data-bs-toggle="collapse" aria-expanded="false">
                                        <i class="fa fa-chevron-down"></i>
                                        <i class="fa fa-triangle-exclamation ms-1 me-1"></i>
                                        <?= gettext('Advanced: Install a specific version instead') ?>
                                    </a>
                                    <div id="advancedVersionCollapse" class="collapse mt-2">
                                        <div class="card card-sm">
                                            <div class="card-body">
                                                <p class="text-secondary small mb-2"><?= gettext('By default the wizard upgrades to the latest version. You may instead choose a specific version below.') ?></p>
                                                <select class="form-select form-select-sm mb-2 admin-max-w-280" id="targetVersionSelect"></select>
                                                <div id="advancedWarningBanner" class="alert alert-danger d-none mb-0 py-2">
                                                    <i class="fa fa-shield-halved me-1"></i>
                                                    <span id="advancedWarningText"></span>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- Security recommendation callout (shown by JS when upgrade is available) -->
                                <div id="securityRecommendationCallout" class="alert alert-warning d-none mb-3">
                                    <div class="d-flex align-items-start gap-2">
                                        <i class="fa fa-shield-halved fa-lg mt-1 flex-shrink-0"></i>
                                        <span><?= gettext('Every ChurchCRM release includes security fixes. We strongly recommend always upgrading to the latest version.') ?></span>
                                    </div>
                                </div>

                                <!-- What you'll gain heading -->
                                <div class="d-flex align-items-center justify-content-between mb-2">
                                    <h4 class="mb-0">
                                        <i class="fa fa-arrow-up me-1 text-success"></i>
                                        <?= gettext("What you'll gain") ?> &mdash;
                                        <span id="whatsNewVersion" class="text-primary fw-semibold"></span>
                                        <span id="recommendedBadge" class="badge bg-success-lt text-success ms-1 d-none"><?= gettext('Recommended') ?></span>
                                    </h4>
                                    <a id="whatsNewChangelogLink" href="#" target="_blank" rel="noopener noreferrer" class="btn btn-ghost-secondary btn-sm d-none">
                                        <i class="fa fa-arrow-up-right-from-square me-1"></i><?= gettext('Full changelog') ?>
                                    </a>
                                </div>

                                <!-- Release notes container: stacked blocks (upgrade) or single note (up-to-date/prerelease), JS-rendered -->
                                <div id="whatsNewNotes" class="mb-4"></div>

                                <button class="btn btn-primary" id="proceedToDownload">
                                    <i class="fa fa-cloud-arrow-down me-1"></i><?= gettext('Download & Apply') ?>
                                </button>
                            </div>

                            <div id="whatsNewError" class="d-none">
                                <div class="alert alert-warning">
                                    <i class="fa fa-triangle-exclamation me-2"></i>
                                    <span id="whatsNewErrorMsg"></span>
                                </div>
                                <p class="text-secondary small mb-2"><?= gettext('You can still proceed with the upgrade without viewing release notes.') ?></p>
                                <button class="btn btn-primary" id="skipWhatsNew">
                                    <?= gettext('Continue Anyway') ?> <i class="fa fa-arrow-right ms-1"></i>
                                </button>
                            </div>
                        </div>

                        <!-- Step 4: Download and Apply Update -->
                        <div id="step-apply" class="content p-4" role="tabpanel" aria-labelledby="step-apply-trigger">
                            <p class="text-secondary mb-3" id="downloadStepDescription"><?= gettext('Download the latest release and apply it to your installation.') ?></p>

                            <div id="downloadStatus"></div>

                            <div id="updateDetails" class="d-none mb-3">
                                <div class="datagrid mb-3">
                                    <div class="datagrid-item">
                                        <div class="datagrid-title"><?= gettext('File Name') ?></div>
                                        <div class="datagrid-content" id="updateFileName"></div>
                                    </div>
                                    <div class="datagrid-item">
                                        <div class="datagrid-title"><?= gettext('SHA-256 checksum') ?></div>
                                        <div class="datagrid-content"><code id="updateSHA256"></code></div>
                                    </div>
                                    <div class="datagrid-item">
                                        <div class="datagrid-title"><?= gettext('Full Path') ?></div>
                                        <div class="datagrid-content"><code id="updateFullPath" class="small"></code></div>
                                    </div>
                                </div>
                                <div>
                                    <h4 class="mb-2"><?= gettext('Release Notes') ?></h4>
                                    <div id="releaseNotes" class="release-notes p-3 border rounded"></div>
                                </div>
                            </div>

                            <div id="applyStatus"></div>

                            <div class="d-none" id="applyButtonContainer">
                                <button class="btn btn-danger" id="applyUpdate">
                                    <i class="fa fa-bolt me-1"></i><?= gettext('Apply Update Now') ?>
                                </button>
                            </div>
                        </div>

                        <!-- Step 5: Complete -->
                        <div id="step-complete" class="content p-4" role="tabpanel" aria-labelledby="step-complete-trigger">
                            <div class="empty py-5">
                                <div class="empty-icon"><i class="fa fa-circle-check text-success fa-4x"></i></div>
                                <p class="empty-title h2"><?= gettext('Upgrade Complete!') ?></p>
                                <p class="empty-subtitle text-secondary"><?= gettext('Your ChurchCRM installation has been successfully upgraded.') ?></p>
                                <div class="alert alert-info text-start mx-auto mt-3 admin-max-w-480">
                                    <ul class="mb-0">
                                        <li><?= gettext('Application files updated to latest version') ?></li>
                                        <li><?= gettext('Database schema upgraded automatically') ?></li>
                                        <li><?= gettext('Orphaned files from previous versions cleaned up') ?></li>
                                    </ul>
                                </div>
                                <div class="mt-3">
                                    <a id="completionChangelogLink" href="#" target="_blank" rel="noopener noreferrer" class="btn btn-ghost-primary btn-sm d-none">
                                        <i class="fa fa-book-open me-1"></i><?= gettext('View release notes') ?>
                                    </a>
                                </div>
                                <div class="mt-4 text-secondary">
                                    <div class="spinner-border spinner-border-sm me-1" role="status"></div>
                                    <span id="upgradeRedirectCountdown"><?= sprintf(gettext('Redirecting in %s seconds...'), '<strong>5</strong>') ?></span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Force Re-install Confirmation Modal -->
<div class="modal fade" id="forceReinstallModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-sm modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-status bg-warning"></div>
            <div class="modal-body text-center py-4">
                <i class="fa fa-triangle-exclamation fa-3x text-warning mb-3"></i>
                <h3><?= gettext('Force Re-install?') ?></h3>
                <p class="text-secondary"><?= gettext('This will re-download and re-apply the current version. It can fix corrupted or modified files.') ?></p>
            </div>
            <div class="modal-footer">
                <div class="w-100">
                    <div class="row">
                        <div class="col">
                            <button type="button" class="btn w-100" data-bs-dismiss="modal"><?= gettext('Cancel') ?></button>
                        </div>
                        <div class="col">
                            <button type="button" class="btn btn-warning w-100" id="confirmForceReinstall"><?= gettext('Reinstall') ?></button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Full Page Spinner Overlay -->
<div id="upgradeSpinner">
    <div class="spinner-content">
        <i class="fa fa-cog fa-spin spinner-icon"></i>
        <h3><?= gettext('Applying System Update...') ?></h3>
        <p><?= gettext('Please do not close this window or refresh the page.') ?></p>
        <p class="text-body-secondary"><?= gettext('This may take several minutes.') ?></p>
    </div>
</div>

<?php require __DIR__ . '/partials/backup-download-form.php'; ?>
<link rel="stylesheet" href="<?= SystemURLs::assetVersioned('/skin/v2/upgrade-wizard.min.css') ?>">
<script src="<?= SystemURLs::assetVersioned('/skin/v2/upgrade-wizard.min.js') ?>"></script>

<!-- System Settings Panel Component -->
<link rel="stylesheet" href="<?= SystemURLs::assetVersioned('/skin/v2/system-settings-panel.min.css') ?>">
<script src="<?= SystemURLs::assetVersioned('/skin/v2/system-settings-panel.min.js') ?>" nonce="<?= SystemURLs::getCSPNonce() ?>"></script>
<script nonce="<?= SystemURLs::getCSPNonce() ?>">
$(document).ready(function() {
    new window.CRM.SettingsPanel().init({
        container: '#upgradeSettingsPanel',
        title: <?= InputUtils::jsonEncodeForScript(gettext('Upgrade Settings')) ?>,
        icon: 'fa-solid fa-sliders',
        autoSave: true,
        settings: [{ name: 'bAllowPrereleaseUpgrade', type: 'boolean', label: <?= InputUtils::jsonEncodeForScript(gettext('Allow Pre-release Upgrades')) ?>, tooltip: <?= InputUtils::jsonEncodeForScript(gettext("Allow system upgrades to releases marked as 'pre release' on GitHub")) ?> }, ...<?= InputUtils::jsonEncodeForScript(SystemConfig::getSettingsConfig(['bReleaseUpdateEmails'])) ?>],
        onSave: function(settings) {
            if (!Object.hasOwn(settings, 'bAllowPrereleaseUpgrade')) return;
            window.CRM.notify(i18next.t('Settings saved. Refreshing upgrade info...'), { type: 'success', delay: 2000 });
            window.CRM.AdminAPIRequest({
                method: 'POST',
                path: 'upgrade/refresh-upgrade-info',
                headers: {
                    'X-CSRF-Token': document.querySelector('#backup-download-form input[name="csrf_token"]')?.value ?? ''
                }
            }).always(function() {
                setTimeout(function() { window.location.reload(); }, 1500);
            });
        }
    });
});
</script>

<?php
require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
?>
