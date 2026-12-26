<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\LocaleInfo;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Plugin\PluginManager;
use ChurchCRM\Utils\CurrencyFormatter;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Service\AdminService;
use ChurchCRM\Service\AppIntegrityService;
use ChurchCRM\Service\TelemetryService;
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


<div class="container-fluid">
    <?php
    $dashboardSwitchActive = 'admin';
    include SystemURLs::getDocumentRoot() . '/Include/partials/dashboard-switch.php';
    include SystemURLs::getDocumentRoot() . '/Include/partials/setup-data-banner.php';
    ?>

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

    <?php if (!empty($formerUsersOffer['offered'])): ?>
    <div class="alert alert-info" role="alert" id="former-users-email-notice">
        <div class="d-flex align-items-start">
            <div class="me-3">
                <i class="fa-solid fa-envelope-open-text fa-2x"></i>
            </div>
            <div class="flex-grow-1">
                <h4 class="alert-heading mb-2"><?= gettext('Tell people how to sign in now.') ?></h4>
                <p class="mb-2">
                    <?= sprintf(gettext('Email the %d people who used to sign in to the Member Portal.'), (int) $formerUsersOffer['pending']) ?>
                    <?= gettext('Their old username and password no longer work.') ?>
                </p>
                <a href="<?= SystemURLs::getRootPath() ?>/admin/member-portal#portal-signin" class="btn btn-primary" id="former-users-email-review">
                    <?= gettext('Review and send') ?>
                </a>
            </div>
        </div>
    </div>
    <?php endif; ?>

<?php
$root = SystemURLs::getRootPath();

PluginManager::init(SystemURLs::getDocumentRoot() . '/plugins');
$activePlugins = array_column(array_filter(PluginManager::getAllPlugins(), static fn (array $plugin): bool => $plugin['isActive']), 'name');

$counts = [
    [gettext('Users'), $userStats['total'], '/admin/system/users', 'fa-user-shield', 'bg-primary'],
    [gettext('Locked'), $userStats['locked'], '/admin/system/users', 'fa-lock', 'bg-warning'],
    [gettext('2FA Enabled'), $userStats['twoFactor'], '/admin/system/users', 'fa-shield-halved', 'bg-success'],
];
$address = implode(', ', array_filter(array_map([SystemConfig::class, 'getValue'], ['sChurchAddress', 'sChurchCity', 'sChurchState', 'sChurchZip'])));
$today = DateTimeUtils::getToday();
// title => [edit path, [label => value]]
$summaries = [
    gettext('Church Information') => ['/admin/system/church-info', [
        gettext('Name') => SystemConfig::getValue('sChurchName'),
        gettext('Address') => $address,
        gettext('Phone') => SystemConfig::getValue('sChurchPhone'),
        gettext('Email') => SystemConfig::getValue('sChurchEmail'),
    ]],
    gettext('Localization & Formats') => ['/admin/system/localization', [
        gettext('Language') => (new LocaleInfo(SystemConfig::getValue('sLanguage'), null))->getName(),
        gettext('Time Zone') => SystemConfig::getValue('sTimeZone'),
        gettext('Date') => $today->format(SystemConfig::getValue('sDateFormatLong')),
        gettext('Currency') => CurrencyFormatter::format(1234.56),
    ]],
];
// [label, path, icon, description]
$taskGroups = [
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
    [gettext('Email'), $root . '/admin/email', $hasEmail, gettext('OK'), gettext('Not set up')],
    ['HTTPS', SystemURLs::attributed('https://docs.churchcrm.io/installation/ssl-https', 'admin_health_https'), $hasHttps, gettext('OK'), gettext('Off')],
    [gettext('Admin Contact'), $root . '/people/person/' . AuthenticationManager::getCurrentUser()->getId() . '/edit', $adminHasEmail, gettext('OK'), gettext('No email')],
    [gettext('File Integrity'), $root . '/admin/system/debug#debug-integrity', $integrityPassed, gettext('OK'), gettext('Failed')],
    [gettext('Orphaned Files'), $root . '/admin/system/orphaned-files', !$hasOrphanedFiles, gettext('None'), count($orphanedFiles) . ' ' . gettext('found')],
    [gettext('Configuration'), $root . '/admin/system/debug', !$hasWarnings, gettext('OK'), count($systemWarnings) . ' ' . gettext('issues')],
];
?>
    <div class="row row-cards mb-3 g-2" id="admin-counts">
        <?php foreach ($counts as [$label, $count, $path, $icon, $colour]): ?>
        <div class="col-12 col-sm-4">
            <a href="<?= $root . $path ?>" class="card card-sm card-link card-link-pop text-decoration-none">
                <div class="card-body">
                    <div class="row align-items-center">
                        <div class="col-auto">
                            <span class="<?= $colour ?> text-white avatar rounded-circle">
                                <i class="fa-solid <?= $icon ?> icon"></i>
                            </span>
                        </div>
                        <div class="col">
                            <div class="fw-medium text-body"><?= InputUtils::escapeHTML((string) $count) ?></div>
                            <div class="text-body-secondary"><?= $label ?></div>
                        </div>
                    </div>
                </div>
            </a>
        </div>
        <?php endforeach; ?>
    </div>

    <div class="row">
        <div class="col-lg-8">
            <div class="row">
                <?php foreach ($summaries as $title => [$path, $rows]): ?>
                <div class="col-md-6">
                    <div class="card mb-4 admin-summary">
                        <div class="card-header d-flex justify-content-between align-items-center">
                            <h3 class="card-title"><?= $title ?></h3>
                            <a href="<?= $root . $path ?>" class="ms-auto"><?= gettext('Edit') ?></a>
                        </div>
                        <dl class="card-body row mb-0">
                            <?php foreach ($rows as $label => $value): ?>
                            <dt class="col-4 text-body-secondary fw-normal"><?= $label ?></dt>
                            <dd class="col-8"><?= InputUtils::escapeHTML($value === '' ? '—' : $value) ?></dd>
                            <?php endforeach; ?>
                        </dl>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <div class="card mb-4" id="admin-plugins">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h3 class="card-title"><?= gettext('Plugins') ?></h3>
                    <a href="<?= $root ?>/plugins/management" class="ms-auto"><?= gettext('Manage') ?></a>
                </div>
                <div class="card-body">
                    <?php foreach ($activePlugins as $name): ?>
                        <span class="badge bg-primary-lt me-1"><?= InputUtils::escapeHTML($name) ?></span>
                    <?php endforeach; ?>
                    <?php if ($activePlugins === []): ?>
                        <span class="text-body-secondary"><?= gettext('None') ?></span>
                    <?php endif; ?>
                </div>
            </div>

            <div class="row">
                <?php foreach ($taskGroups as $groupTitle => $tasks): ?>
                <div class="col-md-6">
                    <div class="card mb-4 admin-task-group">
                        <div class="card-header"><h3 class="card-title"><?= $groupTitle ?></h3></div>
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
                </div>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="card mb-4" id="admin-setup">
                <div class="card-status-top bg-primary"></div>
                <div class="card-header">
                    <h3 class="card-title"><i class="fa-solid fa-rocket"></i> <?= gettext('Set Up Your Data') ?></h3>
                </div>
                <div class="card-body">
                    <p class="text-body-secondary"><?= gettext('Step-by-step setup for your church, plus things to customize as you go.') ?></p>
                    <a href="<?= $root ?>/admin/setup" class="btn btn-primary w-100"><?= gettext('Open setup') ?></a>
                </div>
            </div>

            <div class="card mb-4" id="system-status">
                <div class="card-status-top <?= $healthStatus ? 'bg-success' : 'bg-warning' ?>"></div>
                <div class="card-header">
                    <h3 class="card-title"><i class="fa-solid fa-heart-pulse"></i> <?= gettext('System Health') ?></h3>
                </div>
                <div class="list-group list-group-flush">
                    <?php foreach ($statusRows as [$label, $path, $ok, $okText, $badText]): ?>
                    <a href="<?= InputUtils::escapeAttribute($path) ?>" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center"<?= str_starts_with($path, 'https://docs.') ? ' target="_blank" rel="noopener noreferrer"' : '' ?>>
                        <span><?= $label ?></span>
                        <span class="badge <?= $ok ? 'bg-success-lt text-success' : 'bg-warning-lt text-warning' ?>"><?= $ok ? $okText : $badText ?></span>
                    </a>
                    <?php endforeach; ?>
                    <a href="<?= $root ?>/admin/system/debug#telemetry" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center" id="telemetry-status">
                        <span><?= gettext('Share which pages are used') ?></span>
                        <span class="badge bg-secondary-lt"><?= TelemetryService::capturesPageViews() ? gettext('On') : gettext('Off') ?></span>
                    </a>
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
            <div class="card mb-4">
                <div class="card-status-top bg-primary"></div>
                <div class="card-header">
                    <h3 class="card-title">
                        <i class="fa-solid fa-handshake"></i> <?= gettext('Register Your Church') ?>
                    </h3>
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
<script src="<?= SystemURLs::assetVersioned('/skin/v2/demo-import.min.js') ?>"></script>


<?php include SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
