<?php

use ChurchCRM\Bootstrapper;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\AppIntegrityService;
use ChurchCRM\Service\LocaleService;
use ChurchCRM\Service\SystemService;
use ChurchCRM\Service\TelemetryService;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\SystemIdentity;
use ChurchCRM\Utils\VersionUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$integrityStatus = AppIntegrityService::getIntegrityCheckStatus();
$integrityPassed = $integrityStatus === gettext('Passed');
$failing = AppIntegrityService::getFilesFailingIntegrityCheck();
$failingCount = count($failing);

$orphanedFiles = AppIntegrityService::getOrphanedFiles();
$orphanedCount = count($orphanedFiles);

$localeInfo = LocaleService::getLocaleSetupInfo();
$localeDetected = $localeInfo['systemLocaleDetected'];

$serverTimezone = date_default_timezone_get();
$configuredTimezone = SystemConfig::getValue('sTimeZone');
$currentServerTime = new DateTime('now', new DateTimeZone($serverTimezone));
$serverConfigMismatch = !empty($configuredTimezone) && $configuredTimezone !== $serverTimezone;

$appPrereqs = AppIntegrityService::getApplicationPrerequisites();
$fsPrereqs = AppIntegrityService::getFilesystemPrerequisites();
$prereqFailingCount = 0;
foreach (array_merge($appPrereqs, $fsPrereqs) as $p) {
    if (!$p->isPrerequisiteMet()) {
        $prereqFailingCount++;
    }
}

// Build the summary banner. Each chip links to its card. Orphaned files are only included when present.
$statusChips = [
    [
        'label' => gettext('Integrity'),
        'ok' => $integrityPassed,
        'count' => $integrityPassed ? null : $failingCount,
        'target' => '#debug-integrity',
    ],
    [
        'label' => gettext('Prerequisites'),
        'ok' => $prereqFailingCount === 0,
        'count' => $prereqFailingCount === 0 ? null : $prereqFailingCount,
        'target' => '#debug-prerequisites',
    ],
    [
        'label' => gettext('Locale'),
        'ok' => $localeDetected,
        'count' => null,
        'target' => '#env-locale',
    ],
    [
        'label' => gettext('Time Zone'),
        'ok' => !$serverConfigMismatch,
        'count' => null,
        'target' => '#debug-timezone',
    ],
];
if ($orphanedCount > 0) {
    $statusChips[] = [
        'label' => gettext('Orphaned Files'),
        'ok' => false,
        'count' => $orphanedCount,
        'target' => '#debug-integrity',
    ];
}
$hasAnyIssue = $integrityPassed === false
    || $prereqFailingCount > 0
    || $localeDetected === false
    || $serverConfigMismatch
    || $orphanedCount > 0;
?>

<!-- Status banner: quick-scan summary of every diagnostic on this page. -->
<div id="debug-status-banner" class="card mb-3 <?= $hasAnyIssue ? 'border-warning' : 'border-success' ?>">
    <div class="card-body py-2 px-3">
        <div class="d-flex flex-wrap align-items-center gap-2">
            <strong id="debug-status-banner-headline" class="me-2">
                <?php if ($hasAnyIssue): ?>
                    <i class="fa fa-triangle-exclamation text-warning me-1"></i><?= gettext('Issues detected') ?>
                <?php else: ?>
                    <i class="fa fa-circle-check text-success me-1"></i><?= gettext('All checks passing') ?>
                <?php endif; ?>
            </strong>
            <?php foreach ($statusChips as $chip):
                $chipClass = $chip['ok'] ? 'bg-success-lt text-success' : 'bg-warning-lt text-warning';
                $chipIcon = $chip['ok'] ? 'fa-check' : 'fa-triangle-exclamation';
                $chipInner = '<i class="fa ' . $chipIcon . ' me-1"></i>' . InputUtils::escapeHTML($chip['label']);
                if ($chip['count'] !== null) {
                    $chipInner .= ' <span class="ms-1">' . (int) $chip['count'] . '</span>';
                }
                ?>
                <a href="<?= $chip['target'] ?>" class="badge <?= $chipClass ?> text-decoration-none debug-status-chip"><?= $chipInner ?></a>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<?php
// Environment data: paths (with copy chips), PHP runtime, extensions.
$envPaths = [
    gettext('Installation ID') => SystemIdentity::current(),
    gettext('Install Source') => TelemetryService::installSource() ?? gettext('Unknown'),
    gettext('Root Path')    => SystemURLs::getRootPath() ?: '(empty - top level)',
    gettext('Document Root') => SystemURLs::getDocumentRoot(),
    gettext('Base URL')     => SystemURLs::getURL(),
    gettext('Images Root')  => SystemURLs::getImagesRoot(),
    'DSN'                   => Bootstrapper::getDSN(),
    gettext('Loaded php.ini') => php_ini_loaded_file() ?: gettext('(none)'),
    gettext('Error Log')    => ini_get('error_log') ?: gettext('(PHP default)'),
];

$phpIni = [
    'SAPI'                           => php_sapi_name(),
    gettext('Memory Limit')          => ini_get('memory_limit'),
    gettext('Max Execution Time')    => ini_get('max_execution_time') . 's',
    gettext('Max Upload Size')       => ini_get('upload_max_filesize'),
    gettext('Max POST Size')         => ini_get('post_max_size'),
    'date.timezone'                  => ini_get('date.timezone') ?: gettext('(not set)'),
    gettext('Display Errors')        => ini_get('display_errors') ? gettext('On') : gettext('Off'),
    gettext('Error Reporting')       => (string) ini_get('error_reporting'),
    gettext('Session Handler')       => ini_get('session.save_handler'),
    gettext('Session Save Path')     => ini_get('session.save_path') ?: gettext('(PHP default)'),
];

// OPcache — one of the biggest perf wins for a LAMP PHP app.
$opcacheEnabled = function_exists('opcache_get_status');
$opcacheStatus = null;
if ($opcacheEnabled) {
    $opcacheStatus = @opcache_get_status(false);
}

// Disk space on the images directory (photos live there).
$imagesRoot = SystemURLs::getImagesRoot();
$diskFree = is_dir($imagesRoot) ? @disk_free_space($imagesRoot) : false;
$diskTotal = is_dir($imagesRoot) ? @disk_total_space($imagesRoot) : false;
$fmtBytes = static function ($bytes): string {
    if (!is_numeric($bytes) || $bytes < 0) {
        return '?';
    }
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = 0;
    while ($bytes >= 1024 && $i < count($units) - 1) {
        $bytes /= 1024;
        $i++;
    }
    return sprintf('%.1f %s', $bytes, $units[$i]);
};

$mailOk = SystemConfig::hasValidMailServerSettings();
$integrityTone = $orphanedCount > 0 ? 'danger' : ($integrityPassed ? 'success' : 'warning');
$prereqTone = $prereqFailingCount === 0 ? 'success' : 'warning';
$prereqs = array_merge($appPrereqs, $fsPrereqs);
$prereqProblems = array_filter($prereqs, static fn ($p): bool => !$p->isPrerequisiteMet());
$prereqPassed = array_filter($prereqs, static fn ($p): bool => $p->isPrerequisiteMet());
$prereqRow = static function ($prerequisite) use ($appPrereqs): void {
    $isOk = $prerequisite->isPrerequisiteMet();
    $iconClass = $isOk ? 'fa-check text-success' : ($prerequisite->isSoft() ? 'fa-triangle-exclamation text-warning' : 'fa-xmark text-danger');
    ?>
    <li class="list-group-item px-0 py-1">
        <i class="fa <?= $iconClass ?> me-2"></i>
        <?php if (in_array($prerequisite, $appPrereqs, true)): ?>
            <a href="<?= InputUtils::escapeAttribute($prerequisite->getWikiLink()) ?>" target="_blank" rel="noopener noreferrer"><?= InputUtils::escapeHTML($prerequisite->getName()) ?></a>
        <?php else: ?>
            <?= InputUtils::escapeHTML($prerequisite->getName()) ?>
        <?php endif; ?>
        <?php if (!$isOk && $prerequisite->getWarningMessage() !== null): ?>
            <?php if ($prerequisite->isSoft()): ?>
                <div class="small text-warning"><?= InputUtils::escapeHTML($prerequisite->getStatusText()) ?></div>
            <?php endif; ?>
            <div class="small text-secondary"><?= InputUtils::escapeHTML($prerequisite->getWarningMessage()) ?></div>
        <?php endif; ?>
    </li>
    <?php
};
?>

<div class="row g-3 mb-3">
    <div class="col-12 col-lg-6">
        <div class="card h-100 admin-scroll-anchor" id="debug-integrity">
            <div class="card-status-top bg-<?= $integrityTone ?>"></div>
            <div class="card-header">
                <h4 class="card-title"><i class="fa fa-shield-halved me-2"></i><?= gettext('Application Integrity') ?></h4>
            </div>
            <div class="card-body">
                <?php if ($integrityPassed): ?>
                    <p class="mb-1"><i class="fa fa-circle-check text-success me-2"></i><?= gettext('All system files have passed integrity validation.') ?></p>
                    <p class="text-body-secondary small mb-0"><?= gettext('File signatures match the official release.') ?></p>
                <?php else: ?>
                    <p class="mb-1"><i class="fa fa-triangle-exclamation text-warning me-2"></i><?= sprintf(gettext('%d files have failed integrity validation.'), $failingCount) ?></p>
                    <p class="text-body-secondary small"><?= gettext('Files may be modified or missing. Consider re-deploying from an official release.') ?></p>
                    <a href="<?= SystemURLs::getRootPath() ?>/admin/system/upgrade" class="btn btn-warning">
                        <i class="fa fa-cloud-upload-alt me-2"></i><?= gettext('System Upgrade') ?>
                    </a>
                <?php endif; ?>
                <?php if ($orphanedCount > 0): ?>
                    <hr>
                    <p class="mb-1"><i class="fa fa-triangle-exclamation text-danger me-2"></i><?= sprintf(gettext('%d orphaned files were detected on your server.'), $orphanedCount) ?></p>
                    <p class="text-body-secondary small"><?= gettext('These files are not part of the official release and may pose security risks.') ?></p>
                    <a href="<?= SystemURLs::getRootPath() ?>/admin/system/orphaned-files" class="btn btn-outline-danger">
                        <i class="fa fa-trash me-2"></i><?= gettext('Manage Orphaned Files') ?>
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <div class="col-12 col-lg-6">
        <div class="card h-100 admin-scroll-anchor" id="debug-prerequisites">
            <div class="card-status-top bg-<?= $prereqTone ?>"></div>
            <div class="card-header">
                <h4 class="card-title">
                    <i class="fa fa-list-check me-2"></i><?= gettext('Application Prerequisites') ?>
                    <?php if ($prereqFailingCount > 0): ?>
                        <span class="badge bg-warning-lt text-warning ms-2"><?= $prereqFailingCount ?></span>
                    <?php endif; ?>
                </h4>
            </div>
            <div class="card-body">
                <?php if ($prereqProblems): ?>
                    <ul class="list-group list-group-flush mb-3">
                        <?php array_map($prereqRow, $prereqProblems); ?>
                    </ul>
                <?php endif; ?>
                <details>
                    <summary class="cursor-pointer"><i class="fa fa-circle-check text-success me-2"></i><?= sprintf(gettext('%d checks passed'), count($prereqPassed)) ?></summary>
                    <ul class="list-group list-group-flush mt-2 admin-scroll-300">
                        <?php array_map($prereqRow, $prereqPassed); ?>
                    </ul>
                </details>
            </div>
        </div>
    </div>
    <div class="col-12 col-lg-6">
        <div class="card h-100">
            <div class="card-status-top <?= $mailOk ? 'bg-success' : 'bg-warning' ?>"></div>
            <div class="card-header">
                <h4 class="card-title"><i class="fa fa-envelope me-2"></i><?= gettext('Email') ?></h4>
                <a href="<?= SystemURLs::getRootPath() ?>/admin/email/debug" class="btn btn-sm <?= $mailOk ? 'btn-outline-secondary' : 'btn-warning' ?> ms-auto" title="<?= gettext('Open the email debug tester') ?>">
                    <i class="fa fa-vial me-1"></i><?= gettext('Test') ?>
                </a>
            </div>
            <div class="card-body">
                <table class="table table-sm debug-kv mb-0">
                    <tbody>
                        <tr>
                            <td><?= gettext('SMTP Host') ?></td>
                            <td><?= SystemConfig::getValueForHtml('sSMTPHost') ?: '<span class="text-body-secondary">' . gettext('Not configured') . '</span>' ?></td>
                        </tr>
                        <tr>
                            <td><?= gettext('Settings Valid') ?></td>
                            <td>
                                <?php if ($mailOk): ?>
                                    <span class="badge bg-success-lt text-success"><i class="fa fa-check me-1"></i><?= gettext('Yes') ?></span>
                                <?php else: ?>
                                    <span class="badge bg-warning-lt text-warning"><i class="fa fa-triangle-exclamation me-1"></i><?= gettext('Incomplete') ?></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <div class="col-12 col-lg-6">
        <div class="card h-100 admin-scroll-anchor" id="debug-timezone">
            <div class="card-status-top <?= $serverConfigMismatch ? 'bg-warning' : 'bg-success' ?>"></div>
            <div class="card-header">
                <h4 class="card-title"><i class="fa fa-clock me-2"></i><?= gettext('Timezone Information') ?></h4>
            </div>
            <div class="card-body">
                <table class="table table-sm debug-kv mb-3">
                    <tbody>
                        <tr>
                            <td><?= gettext('System Config') ?></td>
                            <td><?= InputUtils::escapeHTML($configuredTimezone ?: gettext('Not set')) ?></td>
                            <td class="text-end"><span class="badge bg-primary-lt text-primary"><?= gettext('Baseline') ?></span></td>
                        </tr>
                        <tr>
                            <td><?= gettext('PHP Active') ?></td>
                            <td>
                                <?= InputUtils::escapeHTML($serverTimezone) ?>
                                <small class="text-body-secondary d-block"><?= InputUtils::escapeHTML($currentServerTime->format('Y-m-d H:i:s T')) ?></small>
                            </td>
                            <td class="text-end">
                                <?php if ($serverConfigMismatch): ?>
                                    <span class="badge bg-warning-lt text-warning" title="<?= gettext('Does not match system config') ?>"><i class="fa fa-triangle-exclamation me-1"></i><?= gettext('Mismatch') ?></span>
                                <?php elseif (!empty($configuredTimezone)): ?>
                                    <span class="badge bg-success-lt text-success"><i class="fa fa-check"></i></span>
                                <?php else: ?>
                                    <span class="badge bg-secondary-lt"><?= gettext('Default') ?></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <tr>
                            <td><?= gettext('Browser') ?></td>
                            <td>
                                <span id="browser-timezone"><?= gettext('Loading...') ?></span>
                                <small class="text-body-secondary d-block" id="browser-time"></small>
                            </td>
                            <td class="text-end"><span class="badge" id="browser-tz-badge"></span></td>
                        </tr>
                    </tbody>
                </table>
                <div id="timezone-summary">
                    <small class="text-body-secondary"><?= gettext('Comparing timezones...') ?></small>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="card mb-3 admin-scroll-anchor" id="debug-environment">
    <div class="card-header">
        <h4 class="card-title"><i class="fa fa-server me-2"></i><?= gettext('Environment') ?></h4>
    </div>
    <div class="card-body">
                <ul class="nav nav-tabs" role="tablist">
                    <li class="nav-item" role="presentation"><a class="nav-link active" id="env-app-tab" data-bs-toggle="tab" href="#env-app" role="tab"><?= gettext('App') ?></a></li>
                    <li class="nav-item" role="presentation"><a class="nav-link" id="env-server-tab" data-bs-toggle="tab" href="#env-server" role="tab"><?= gettext('Server') ?></a></li>
                    <li class="nav-item" role="presentation"><a class="nav-link" id="env-db-tab" data-bs-toggle="tab" href="#env-db" role="tab"><?= gettext('Database') ?></a></li>
                    <li class="nav-item" role="presentation"><a class="nav-link" id="env-php-tab" data-bs-toggle="tab" href="#env-php" role="tab">PHP</a></li>
                    <li class="nav-item" role="presentation"><a class="nav-link" id="env-web-tab" data-bs-toggle="tab" href="#env-web" role="tab"><?= gettext('Web Server') ?></a></li>
                    <li class="nav-item" role="presentation"><a class="nav-link" id="env-locale-tab" data-bs-toggle="tab" href="#env-locale" role="tab"><?= gettext('Locale') ?></a></li>
                </ul>
                <div class="tab-content pt-3">
                    <!-- App -->
                    <div class="tab-pane fade show active" id="env-app" role="tabpanel">
                        <table class="table table-sm debug-kv mb-0">
                            <tbody>
                                <tr>
                                    <td><?= gettext('Software Version') ?></td>
                                    <td><?= VersionUtils::getInstalledVersion() ?></td>
                                </tr>
                                <?php foreach ($envPaths as $label => $value) {
                                    $safeValue = InputUtils::escapeHTML((string) $value);
                                    $copyAttr = InputUtils::escapeAttribute((string) $value);
                                ?>
                                    <tr>
                                        <td><?= InputUtils::escapeHTML($label) ?></td>
                                        <td>
                                            <div class="d-flex align-items-center gap-2">
                                                <code class="debug-code flex-grow-1"><?= $safeValue ?></code>
                                                <button type="button" class="btn btn-sm btn-ghost-secondary copy-btn" data-copy="<?= $copyAttr ?>" title="<?= gettext('Copy to clipboard') ?>" aria-label="<?= gettext('Copy to clipboard') ?>">
                                                    <i class="fa-solid fa-copy"></i>
                                                </button>
                                            </div>
                                        </td>
                                    </tr>
                                <?php } ?>
                            </tbody>
                        </table>
                    </div>
                    <!-- Server -->
                    <div class="tab-pane fade" id="env-server" role="tabpanel">
                        <table class="table table-sm debug-kv mb-0">
                            <tbody>
                                <tr><td><?= gettext('Hostname') ?></td><td><?= InputUtils::escapeHTML((string) gethostname()) ?></td></tr>
                                <tr><td><?= gettext('IP Address') ?></td><td><?= InputUtils::escapeHTML($_SERVER['SERVER_ADDR'] ?? '') ?></td></tr>
                                <tr><td><?= gettext('Platform') ?></td><td><?= InputUtils::escapeHTML(php_uname()) ?></td></tr>
                                <tr><td><?= gettext('Web Server') ?></td><td><?= InputUtils::escapeHTML($_SERVER['SERVER_SOFTWARE'] ?? '') ?></td></tr>
                                <?php if ($diskTotal && $diskFree): ?>
                                    <?php $usedPct = max(0, min(100, (int) round((($diskTotal - $diskFree) / $diskTotal) * 100))); ?>
                                    <tr>
                                        <td><?= gettext('Disk (Images Root)') ?></td>
                                        <td>
                                            <div class="d-flex align-items-center gap-2">
                                                <span class="flex-grow-1"><?= $fmtBytes($diskTotal - $diskFree) ?> <span class="text-body-secondary">/ <?= $fmtBytes($diskTotal) ?></span></span>
                                                <div class="progress flex-grow-1 admin-progress-hairline-disk">
                                                    <div class="progress-bar <?= $usedPct > 90 ? 'bg-danger' : ($usedPct > 75 ? 'bg-warning' : 'bg-success') ?>" style="width: <?= $usedPct ?>%;"></div>
                                                </div>
                                                <small class="text-body-secondary"><?= $usedPct ?>%</small>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <!-- Database -->
                    <div class="tab-pane fade" id="env-db" role="tabpanel">
                        <table class="table table-sm debug-kv mb-0">
                            <tbody>
                                <tr><td><?= gettext('Server Version') ?></td><td><?= InputUtils::escapeHTML(SystemService::getDBServerVersion()) ?></td></tr>
                                <tr><td><?= gettext('Connection') ?></td>
                                    <td>
                                        <?php try {
                                            $row = \Propel\Runtime\Propel::getReadConnection('default')
                                                ->query("SELECT @@character_set_database AS charset, @@collation_database AS collation")
                                                ->fetch(\PDO::FETCH_ASSOC);
                                            $charset = $row['charset'] ?? '?';
                                            $collation = $row['collation'] ?? '?';
                                        } catch (\Throwable $e) {
                                            $charset = $collation = '?';
                                        }
                                        ?>
                                        <?= gettext('Charset') ?>: <code class="debug-code"><?= InputUtils::escapeHTML($charset) ?></code>
                                        <span class="ms-2"><?= gettext('Collation') ?>: <code class="debug-code"><?= InputUtils::escapeHTML($collation) ?></code></span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <!-- PHP -->
                    <div class="tab-pane fade" id="env-php" role="tabpanel">
                        <table class="table table-sm debug-kv mb-3">
                            <tbody>
                                <tr><td><?= gettext('PHP Version') ?></td><td><?= PHP_VERSION ?></td></tr>
                                <?php foreach ($phpIni as $label => $value) { ?>
                                    <tr><td><?= InputUtils::escapeHTML($label) ?></td><td><code class="debug-code"><?= InputUtils::escapeHTML((string) $value) ?></code></td></tr>
                                <?php } ?>
                            </tbody>
                        </table>

                        <h6 class="text-body-secondary mt-3 mb-2">OPcache</h6>
                        <?php if ($opcacheEnabled && $opcacheStatus && !empty($opcacheStatus['opcache_enabled'])):
                            $hits = $opcacheStatus['opcache_statistics']['hits'] ?? 0;
                            $misses = $opcacheStatus['opcache_statistics']['misses'] ?? 0;
                            $hitRate = ($hits + $misses) > 0 ? round($hits / ($hits + $misses) * 100, 1) : 0;
                            $memUsed = $opcacheStatus['memory_usage']['used_memory'] ?? 0;
                            $memFree = $opcacheStatus['memory_usage']['free_memory'] ?? 0;
                            $memTotal = $memUsed + $memFree;
                        ?>
                            <table class="table table-sm debug-kv mb-3">
                                <tbody>
                                    <tr><td><?= gettext('Status') ?></td><td><span class="badge bg-success-lt text-success"><i class="fa fa-check me-1"></i><?= gettext('Enabled') ?></span></td></tr>
                                    <tr><td><?= gettext('Hit Rate') ?></td><td><?= $hitRate ?>%</td></tr>
                                    <tr><td><?= gettext('Memory') ?></td><td><?= $fmtBytes($memUsed) ?> <span class="text-body-secondary">/ <?= $fmtBytes($memTotal) ?></span></td></tr>
                                </tbody>
                            </table>
                        <?php else: ?>
                            <p class="text-body-secondary mb-3"><i class="fa fa-info-circle me-1"></i><?= gettext('OPcache is not enabled. Enabling it is a low-risk way to speed up PHP page loads.') ?></p>
                        <?php endif; ?>

                    </div>
                    <!-- Web Server -->
                    <div class="tab-pane fade" id="env-web" role="tabpanel">
                        <p class="mb-2"><strong><?= InputUtils::escapeHTML($_SERVER['SERVER_SOFTWARE'] ?? '') ?></strong></p>
                        <?php if (function_exists('apache_get_modules')) {
                            $modules = apache_get_modules();
                            sort($modules);
                        ?>
                            <p class="text-body-secondary small mb-2"><?= sprintf(gettext('%d modules loaded'), count($modules)) ?></p>
                            <div class="d-flex flex-wrap gap-1 admin-scroll-240">
                                <?php foreach ($modules as $module): ?>
                                    <span class="badge bg-light text-dark"><?= InputUtils::escapeHTML($module) ?></span>
                                <?php endforeach; ?>
                            </div>
                        <?php } else { ?>
                            <p class="text-body-secondary mb-0"><?= gettext('Unable to list web server modules (non-Apache SAPI).') ?></p>
                        <?php } ?>
                    </div>
                    <!-- Locale -->
                    <div class="tab-pane fade" id="env-locale" role="tabpanel">
                        <div class="alert <?= $localeDetected ? 'alert-success' : 'alert-warning' ?> mb-3">
                            <i class="fa <?= $localeDetected ? 'fa-circle-check' : 'fa-triangle-exclamation' ?> me-2"></i>
                            <strong><?= gettext('System Locale Support') ?></strong><br>
                            <small><?= InputUtils::escapeHTML($localeInfo['systemLocaleSupportSummary']) ?></small>
                        </div>
                        <table class="table table-sm mb-0">
                            <thead>
                                <tr>
                                    <th><?= gettext('Language') ?></th>
                                    <th class="text-center admin-col-100"><?= gettext('Installed on Server') ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($localeInfo['supportedLocales']) > 0): ?>
                                    <?php foreach ($localeInfo['supportedLocales'] as $locale): ?>
                                        <tr>
                                            <td>
                                                <div class="debug-locale-name"><?= InputUtils::escapeHTML($locale['name']) ?></div>
                                                <small class="text-body-secondary debug-locale-code"><?= InputUtils::escapeHTML($locale['locale']) ?></small>
                                            </td>
                                            <td class="text-center align-middle">
                                                <?php if ($locale['systemAvailable']): ?>
                                                    <span class="badge bg-green-lt text-green"><i class="fa fa-check me-1"></i><?= gettext('Yes') ?></span>
                                                <?php else: ?>
                                                    <span class="badge bg-light text-dark"><i class="fa fa-xmark me-1"></i><?= gettext('No') ?></span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="2" class="text-body-secondary text-center"><?= gettext('No locales configured') ?></td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
    </div>
</div>

    <!-- Anonymous Telemetry configuration card -->
    <?php
    $telemetryLevel = TelemetryService::getLevel();
    $levelLabel = $telemetryLevel === TelemetryService::LEVEL_FULL ? gettext('Full') : gettext('Default');
    ?>
    <div class="card admin-scroll-anchor" id="telemetry">
        <div class="card-status-top bg-success"></div>
        <div class="card-header">
            <h4 class="card-title">
                <i class="fa-solid fa-broadcast-tower me-2"></i><?= gettext('Anonymous Telemetry') ?>
                <span class="badge bg-success-lt text-success ms-2"><?= InputUtils::escapeHTML($levelLabel) ?></span>
            </h4>
        </div>
        <div class="card-body">
            <div class="row g-3">
                <div class="col-12 col-md-6">
                    <p id="telemetry-default-description"><?= gettext('Both levels send error reports, install/upgrade events, system info, and broad people and family size ranges (including zero). Neither sends individual records.') ?></p>
                    <label class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" role="switch" id="telemetry-page-usage"
                               <?= $telemetryLevel === TelemetryService::LEVEL_FULL ? 'checked' : '' ?>>
                        <span class="form-check-label"><?= gettext('Share which pages are used') ?></span>
                    </label>
                    <p class="text-secondary small mt-2 mb-0">
                        <?= gettext('Sending to') ?> <code class="debug-code"><?= InputUtils::escapeHTML(TelemetryService::POSTHOG_ENDPOINT) ?></code>
                    </p>
                </div>
                <div class="col-12 col-md-6">
                    <details class="mb-3">
                        <summary class="cursor-pointer fw-semibold"><?= gettext('What is sent') ?></summary>
                    <div class="table-responsive mt-2">
                        <table class="table table-sm mb-2">
                            <thead><tr><th><?= gettext('Data') ?></th><th><?= gettext('Purpose') ?></th></tr></thead>
                            <tbody>
                                <tr><td><?= gettext('Installation UUID') ?></td><td><?= gettext('Count unique installs') ?></td></tr>
                                <tr><td><?= gettext('ChurchCRM version') ?></td><td><?= gettext('Track adoption') ?></td></tr>
                                <tr><td><?= gettext('Installation profile') ?></td><td><?= gettext('Separate production, demo, and test installs') ?></td></tr>
                                <tr><td><?= gettext('Database engine and major/minor version') ?></td><td><?= gettext('Understand database compatibility') ?></td></tr>
                                <tr><td><?= gettext('Locale') ?></td><td><?= gettext('Prioritize translations') ?></td></tr>
                                <tr><td><?= gettext('Page route') ?> <span class="badge bg-info-lt text-info ms-1"><?= gettext('full only') ?></span></td><td><?= gettext('Understand feature usage') ?></td></tr>
                                <tr><td><?= gettext('Church country') ?></td><td><?= gettext('Understand where ChurchCRM is used') ?></td></tr>
                                <tr><td><?= gettext('PHP Version') ?></td><td><?= gettext('Plan runtime support') ?></td></tr>
                                <tr><td><?= gettext('OS family') ?></td><td><?= gettext('Understand deployments') ?></td></tr>
                                <tr><td><?= gettext('Time zone and whether installed in a subdirectory') ?></td><td><?= gettext('Understand deployments') ?></td></tr>
                                <tr><td><?= gettext('People and family counts as ranges, including empty tables') ?></td><td><?= gettext('Understand church size without sending records') ?></td></tr>
                                <tr><td><?= gettext('Sent on install and upgrade: approved plugin IDs, which are active, and a count of other plugins') ?></td><td><?= gettext('Understand plugin usage') ?></td></tr>
                                <tr><td><?= gettext('Plugin details are also sent each Monday (UTC) at both sharing levels') ?></td><td><?= gettext('Keep plugin usage current') ?></td></tr>
                                <tr><td><?= gettext('Telemetry sharing level') ?></td><td><?= gettext('Record whether Default or Full sharing is selected') ?></td></tr>
                                <tr><td><?= gettext('Install and upgrade problems: failed checks, missing or changed release files, database errors') ?></td><td><?= gettext('Fix installation and upgrade failures') ?></td></tr>
                                <tr><td><?= gettext('Denied access: page pattern, required permission and permission flags') ?></td><td><?= gettext('Find permission problems') ?></td></tr>
                                <tr><td><?= gettext('Install source and container engine') ?></td><td><?= gettext('Understand how ChurchCRM is installed and run') ?></td></tr>
                                <tr><td><?= gettext('Log level + message') ?></td><td><?= gettext('Catch recurring errors') ?></td></tr>
                                <tr><td><?= gettext('JS exceptions') ?></td><td><?= gettext('Catch JS errors') ?></td></tr>
                                <tr><td><?= gettext('Installation and upgrade results, previous version on upgrades, and a daily check-in while in use') ?></td><td><?= gettext('Count active installations and upgrade outcomes') ?></td></tr>
                                <tr><td><?= gettext('Number of accounts signed in during the last 30 days, as a range (1, 2-5, 6+)') ?></td><td><?= gettext('Understand team size') ?></td></tr>
                                <tr><td><?= gettext('Number of user accounts, as a range (1, 2-5, 6-10, 11-25, 26+)') ?></td><td><?= gettext('Understand team size') ?></td></tr>
                            </tbody>
                        </table>
                    </div>
                    </details>
                    <strong class="d-block mb-1 small"><?= gettext('Never sent') ?></strong>
                    <ul class="mb-0 ps-3 small text-secondary">
                        <li><?= gettext('Church name, address, or contact details') ?></li>
                        <li><?= gettext('User names or emails') ?></li>
                        <li><?= gettext('Member or family records') ?></li>
                        <li><?= gettext('Financial data') ?></li>
                        <li><?= gettext('IP addresses') ?></li>
                        <li><?= gettext('URLs with query strings (record IDs are stripped)') ?></li>
                    </ul>
                    <p class="small text-secondary mt-2 mb-0">
                        <?= gettext('No tier sends your web address or server name. Test installations send nothing. Telemetry is sent to PostHog in the United States.') ?>
                    </p>
                </div>
            </div>
        </div>
    </div>

<script nonce="<?= SystemURLs::getCSPNonce() ?>">
    window.CRM.debugPage = <?= InputUtils::jsonEncodeForScript([
        'serverTimezone'     => $serverTimezone,
        'configuredTimezone' => $configuredTimezone,
        'text'               => [
            'unknown'        => gettext('Unknown'),
            'mismatch'       => gettext('Mismatch'),
            'issuesDetected' => gettext('Issues detected'),
            'allMatch'       => gettext('All time zones match'),
            'mismatchOne'    => gettext('mismatch detected'),
            'mismatchMany'   => gettext('mismatches detected'),
            'browserDiffers' => gettext('Browser differs from system config - dates may display incorrectly for this user.'),
        ],
    ], JSON_UNESCAPED_UNICODE) ?>;
</script>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/debug.min.js') ?>"></script>
<?php
require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
