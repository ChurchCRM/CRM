<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\AdminService;
use ChurchCRM\Service\AppIntegrityService;
use ChurchCRM\Utils\InputUtils;

include SystemURLs::getDocumentRoot() . '/Include/Header.php';

// Initialize admin service for dashboard checks
$adminService = new AdminService();
$systemWarnings = $adminService->getSystemWarnings();
$hasWarnings = count($systemWarnings) > 0;

// Check for configuration URL errors
$urlError = $adminService->getConfigurationURLError();
$hasURLError = $urlError !== null;

// Get system status info
$integrityStatus = AppIntegrityService::getIntegrityCheckStatus();
$integrityPassed = $integrityStatus === 'Passed';
$orphanedFiles = AppIntegrityService::getOrphanedFiles();
$hasOrphanedFiles = count($orphanedFiles) > 0;

// Calculate overall health status
$healthStatus = $integrityPassed && !$hasOrphanedFiles && !$adminService->hasCriticalWarnings() && !$hasURLError;

?>

<!-- Load admin dashboard CSS -->
<link rel="stylesheet" href="<?= SystemURLs::assetVersioned('/skin/v2/admin-dashboard.min.css') ?>">

<div class="container-fluid">
    <?php if ($hasURLError): ?>
    <!-- Configuration URL Error Alert -->
    <div class="alert alert-danger alert-dismissible fade show" role="alert">
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        <div class="d-flex align-items-start">
            <div class="me-3 mt-1">
                <i class="fa-solid fa-circle-exclamation fa-3x"></i>
            </div>
            <div class="flex-grow-1">
                <h4 class="alert-heading mb-3">
                    <i class="fa-solid fa-triangle-exclamation me-2"></i><?= gettext('Critical Configuration Error') ?>
                </h4>
                
                <div class="card border-0 mb-3">
                    <div class="card-body bg-surface">
                        <h6 class="text-danger mb-2"><strong><?= gettext('Error') ?>:</strong></h6>
                        <p class="mb-0 text-body"><strong><?= $urlError['message'] ?></strong></p>
                    </div>
                </div>

                <div class="mb-3">
                    <h6 class="mb-2"><?= gettext('Current $URL[0] value') ?>:</h6>
                    <div class="p-3 bg-dark rounded admin-url-box">
                        <code class="text-warning admin-code-lg"><?= InputUtils::escapeHTML($urlError['url']) ?></code>
                    </div>
                </div>

                <div class="card border-0 mb-3">
                    <div class="card-body bg-surface">
                        <h6 class="text-body mb-3"><strong><?= gettext('How to Fix') ?>:</strong></h6>
                        <ol class="mb-2 ps-3 text-body">
                            <li class="mb-2"><?= gettext('Connect to your server via SSH, FTP, or your hosting control panel') ?></li>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                            <li class="mb-2"><?= gettext('Find the line') ?>: <code>$URL[0] = '...';</code></li>
                            <li class="mb-2"><?= gettext('Update it to a valid URL that') ?>:
                                <ul class="mt-1">
                                    <li><?= gettext('Starts with http:// or https://') ?></li>
                                    <li><?= gettext('Ends with a trailing slash (/)') ?></li>
                                </ul>
                            </li>
                            <li><?= gettext('Save the file and refresh this page') ?></li>
                        </ol>
                    </div>
                </div>

                <div class="card border-success mb-0">
                    <div class="card-status-top bg-success"></div>
                    <div class="card-header">
                        <h6 class="mb-0"><i class="fa-solid fa-circle-check me-2"></i><?= gettext('Valid Examples') ?>:</h6>
                    </div>
                    <div class="card-body bg-surface">
                        <div class="mb-2">
                            <small class="text-body-secondary"><?= gettext('Local development') ?>:</small><br>
                            <code class="text-success admin-code-inherit">$URL[0] = 'http://localhost/';</code>
                        </div>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                            <code class="text-success admin-code-inherit">$URL[0] = 'https://www.yourdomain.com/churchcrm/';</code>
                        </div>
                        <div>
                            <small class="text-body-secondary"><?= gettext('Custom port') ?>:</small><br>
                            <code class="text-success admin-code-inherit">$URL[0] = 'https://www.yourdomain.com:8080/app/';</code>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($hasWarnings): ?>
    <!-- System Warnings Alert -->
    <div class="alert alert-warning alert-dismissible fade show" role="alert">
        <div class="d-flex align-items-start">
            <div class="me-3">
                <i class="fa-solid fa-triangle-exclamation fa-2x"></i>
            </div>
            <div class="flex-grow-1">
                <strong><?= gettext('System Configuration') ?>:</strong>
                <?php 
                $warningLinks = [];
                foreach ($systemWarnings as $warning) {
                    $warningLinks[] = '<a href="' . InputUtils::escapeAttribute($warning['link']) . '" class="alert-link">' . InputUtils::escapeHTML($warning['title']) . '</a>'
                        . ($warning['severity'] === 'warning' ? ': ' . InputUtils::escapeHTML($warning['desc']) : '');
                }
                echo implode(' · ', $warningLinks);
                ?>
            </div>
            </div>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
    <?php endif; ?>

    <?php if (!empty($timerJobsStale)): ?>
    <!-- Scheduled tasks (timer jobs) have not run recently — issue #9724 -->
    <div class="alert alert-warning" role="alert" id="timer-jobs-stale-warning">
        <div class="d-flex align-items-start">
            <div class="me-3">
                <i class="fa-solid fa-clock-rotate-left fa-2x"></i>
            </div>
            <div class="flex-grow-1">
                <h4 class="alert-heading mb-2"><?= gettext('Scheduled tasks are not running') ?></h4>
                <p class="mb-2">
                    <?php if (empty($timerJobsLastRun)): ?>
                        <?= gettext('Background jobs (birthday emails and every plugin scheduled task) have never run on this installation.') ?>
                    <?php else: ?>
                        <?= sprintf(gettext('Background jobs (birthday emails and every plugin scheduled task) last ran on %s.'), InputUtils::escapeHTML($timerJobsLastRun)) ?>
                    <?php endif; ?>
                    <?= sprintf(gettext('Expected interval between runs (hours): %d.'), (int) $timerJobsStaleHours) ?>
                </p>
                <p class="mb-2">
                    <?= gettext('Without a scheduler these jobs only run when somebody loads a page, so a quiet weekday sends no scheduled mail at all. Add a cron entry that runs the task runner hourly, as the same user your web server runs as') ?>:
                </p>
                <pre class="mb-2"><code id="timer-jobs-cron-command">0 * * * * <?= InputUtils::escapeHTML($timerJobsCronCommand ?? '') ?></code></pre>
                <p class="mb-0 small text-muted">
                    <?= sprintf(gettext('The page-load fallback keeps working meanwhile. Change how long ChurchCRM waits before showing this warning with the %1$s setting, or set it to 0 to hide it.'), '<a href="' . SystemURLs::getRootPath() . '/admin/settings#scheduledTasksSettings">' . gettext('Scheduled Tasks') . '</a>') ?>
                </p>
            </div>
        </div>
    </div>
    <?php endif; ?>


    <?php if (!empty($formerPortalAccounts)): ?>
    <div class="alert alert-info" role="alert" id="former-portal-accounts-notice" data-csrf-token="<?= InputUtils::escapeAttribute($csrfToken) ?>">
        <div class="d-flex align-items-start">
            <div class="me-3">
                <i class="fa-solid fa-right-to-bracket fa-2x"></i>
            </div>
            <div class="flex-grow-1">
                <h4 class="alert-heading mb-2"><?= gettext('Member sign-in is off.') ?></h4>
                <p class="mb-2">
                    <?= sprintf(gettext('People who used to sign in to the Member Portal: %d'), (int) $formerPortalAccounts) ?>.
                    <?= gettext('Their old logins were removed by the upgrade. Turn on member sign-in so they can sign in with their own email.') ?>
                </p>
                <p class="mb-2" id="former-portal-accounts-email">
                    <?= gettext('Member sign-in emails each person a code, so email (SMTP) must work before you turn it on.') ?>
                    <?php if (empty($hasEmail)): ?>
                        <a href="<?= SystemURLs::getRootPath() ?>/admin/email" id="former-portal-accounts-email-setup"><?= gettext('Set up email first.') ?></a>
                    <?php endif; ?>
                </p>
                <div class="d-flex flex-wrap gap-2">
                    <a href="<?= SystemURLs::getRootPath() ?>/admin/member-portal#portal-signin" class="btn btn-primary" id="former-portal-accounts-turn-on">
                        <?= gettext('Turn on member sign-in') ?>
                    </a>
                    <button type="button" class="btn btn-ghost-secondary js-dismiss-former-portal-accounts">
                        <?= gettext('Dismiss') ?>
                    </button>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

<?php
$root = SystemURLs::getRootPath();
// [label, path, icon, description]
$taskGroups = [
    gettext('Church setup') => [
        [gettext('Church Information'), '/admin/system/church-info', 'fa-church', gettext('Name, address, contact details')],
        [gettext('Localization & Formats'), '/admin/system/localization', 'fa-globe', gettext('Language, time zone, date & phone formats')],
        [gettext('Configure Email'), '/admin/email', 'fa-envelope', gettext('SMTP server for sending emails')],
        [gettext('Add Your Data'), '/admin/get-started', 'fa-users', gettext('Import, restore, or enter manually')],
        [gettext('Feature Toggles'), '/admin/system/feature-toggles', 'fa-toggle-on', ''],
        [gettext('Plugins'), '/plugins/management', 'fa-plug', gettext('MailChimp, backups, and more')],
    ],
    gettext('Database') => [
        [gettext('Back Up Database'), '/admin/system/backup', 'fa-download', ''],
        [gettext('Restore Database'), '/admin/system/restore', 'fa-upload text-warning', gettext('Restore from a backup file. Erases existing data.')],
        [gettext('Reset Database'), '/admin/system/reset', 'fa-triangle-exclamation text-danger', gettext('Clear all data and start fresh. Cannot be undone.')],
    ],
    gettext('Troubleshooting') => [
        [gettext('System Logs'), '/admin/system/logs', 'fa-file-lines', gettext('View and manage system log files for debugging.')],
        [gettext('Debug'), '/admin/system/debug', 'fa-bug', gettext('System diagnostic information and configuration')],
    ],
];
$statusRows = [
    [gettext('File Integrity'), '/admin/system/debug#debug-integrity', $integrityPassed, gettext('OK'), gettext('Failed')],
    [gettext('Orphaned Files'), '/admin/system/orphaned-files', !$hasOrphanedFiles, gettext('None'), count($orphanedFiles) . ' ' . gettext('found')],
    [gettext('Configuration'), '/admin/system/debug', !$hasWarnings, gettext('OK'), count($systemWarnings) . ' ' . gettext('issues')],
];
?>
    <div class="row">
        <div class="col-lg-8">
            <?php if (!$allDone): ?>
            <div class="card shadow-sm border-0 mb-4 setup-progress-card">
                <div class="card-status-top bg-primary"></div>
                <div class="card-header py-2 d-flex align-items-center justify-content-between">
                    <h5 class="mb-0">
                        <i class="fa-solid fa-list-check me-1"></i> <?= gettext('Setup Progress') ?>
                    </h5>
                    <small class="text-secondary"><?= $completedSteps ?>/<?= $totalSteps ?> <?= gettext('complete') ?></small>
                </div>
                <div class="card-body p-0">
                    <!-- Progress bar -->
                    <div class="progress admin-progress-thin">
                        <div class="progress-bar bg-success" role="progressbar"
                             style="width: <?= round(($completedSteps / $totalSteps) * 100) ?>%"
                             aria-valuenow="<?= round(($completedSteps / $totalSteps) * 100) ?>"
                             aria-valuemin="0"
                             aria-valuemax="100"></div>
                    </div>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($setupChecklist as $step): ?>
                        <li class="list-group-item px-3 py-2">
                            <div class="d-flex align-items-center">
                                <div class="me-3 admin-step-icon-box">
                                    <?php if ($step['done']): ?>
                                        <i class="fa-solid fa-circle-check text-success"></i>
                                    <?php else: ?>
                                        <i class="fa-regular fa-circle text-body-secondary"></i>
                                    <?php endif; ?>
                                </div>
                                <div class="flex-grow-1 <?= $step['done'] ? 'text-body-secondary' : '' ?>">
                                    <span class="fw-semibold <?= $step['done'] ? '' : 'text-body' ?> fs-4">
                                        <?= $step['label'] ?>
                                    </span>
                                    <?php if (!$step['done']): ?>
                                        <br><small class="text-body-secondary"><?= $step['desc'] ?></small>
                                    <?php endif; ?>
                                </div>
                                <?php if (!$step['done']): ?>
                                <a href="<?= $step['link'] ?>" <?= strpos($step['link'], 'http') === 0 ? 'target="_blank"' : '' ?> class="btn btn-sm btn-outline-primary ms-3 flex-shrink-0">
                                    <?= gettext('Set up') ?> <i class="fa-solid fa-arrow-right fa-xs ms-1"></i>
                                </a>
                                <?php endif; ?>
                            </div>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
            <?php endif; ?>

            <?php $columns = array_chunk($taskGroups, 1, true); ?>
            <div class="row">
                <?php foreach ([$columns[0], $columns[1] + $columns[2]] as $column): ?>
                <div class="col-md-6">
                    <?php foreach ($column as $groupTitle => $tasks): ?>
                    <div class="card mb-4 admin-task-group">
                        <div class="card-header py-2"><h5 class="mb-0"><?= $groupTitle ?></h5></div>
                        <div class="list-group list-group-flush">
                            <?php foreach ($tasks as [$label, $path, $icon, $description]): ?>
                            <a href="<?= $root . $path ?>" class="list-group-item list-group-item-action d-flex align-items-start gap-3">
                                <i class="fa-solid fa-fw mt-1 <?= $icon ?>"></i>
                                <span>
                                    <span class="fw-semibold d-block"><?= $label ?></span>
                                    <?php if ($description !== ''): ?>
                                    <small class="text-body-secondary"><?= $description ?></small>
                                    <?php endif; ?>
                                </span>
                            </a>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="card mb-4" id="system-status">
                <div class="card-status-top <?= $healthStatus ? 'bg-success' : 'bg-warning' ?>"></div>
                <div class="card-header py-2">
                    <h5 class="mb-0"><i class="fa-solid fa-heart-pulse"></i> <?= gettext('System Health') ?></h5>
                </div>
                <div class="list-group list-group-flush">
                    <?php foreach ($statusRows as [$label, $path, $ok, $okText, $badText]): ?>
                    <a href="<?= $root . $path ?>" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center">
                        <span><?= $label ?></span>
                        <span class="badge <?= $ok ? 'bg-success-lt text-success' : 'bg-warning-lt text-warning' ?>"><?= $ok ? $okText : $badText ?></span>
                    </a>
                    <?php endforeach; ?>
                </div>
                <div class="card-footer d-flex justify-content-between small">
                    <span class="text-body-secondary" id="latest-release">
                        <?php if ($latestRelease !== null): ?>
                            <?= sprintf(gettext('Latest release: %s'), InputUtils::escapeHTML($latestRelease)) ?>
                        <?php endif; ?>
                    </span>
                    <a href="<?= $root ?>/admin/system/upgrade"><i class="fa-solid fa-arrow-up me-1"></i><?= gettext('Upgrade') ?></a>
                </div>
            </div>

            <!-- Register Your Church Card -->
            <div class="card shadow-sm border-0 mb-4">
                <div class="card-status-top bg-primary"></div>
                <div class="card-header py-2">
                    <h5 class="mb-0">
                        <i class="fa-solid fa-handshake"></i> <?= gettext('Register Your Church') ?>
                    </h5>
                </div>
                <div class="card-body">
                    <p class="small text-body-secondary mb-3"><?= gettext('Join the ChurchCRM community and help us improve by sharing your information. It takes less than a minute!') ?></p>
                    <a href="https://forms.gle/F1xgoBaWUD1Fy7Bn9" target="_blank" rel="noopener noreferrer" class="btn btn-primary w-100">
                        <i class="fa-solid fa-arrow-up-right-from-square"></i><?= gettext('Register Now') ?>
                    </a>
                    <p class="small text-body-secondary mt-3 mb-0"><i class="fa-solid fa-shield-halved"></i> <?= gettext('Your privacy is important. We never share your information with third parties.') ?></p>
                </div>
            </div>
        </div>
    </div>
</div>


<!-- Load admin dashboard JavaScript -->
<script src="<?= SystemURLs::assetVersioned('/skin/v2/admin-dashboard.min.js') ?>"></script>
<script src="<?= SystemURLs::assetVersioned('/skin/js/importDemoData.js') ?>"></script>


<?php include SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
