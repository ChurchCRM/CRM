<?php


use ChurchCRM\Service\LocaleService;/**
 * Standalone Tabler layout for pages that render without the application:
 * the PHP requirements check and the public error pages.
 *
 * Plain PHP with no autoloader, Config.php or gettext dependency, written in
 * syntax that still parses on the unsupported PHP versions php-error.php reports.
 * Styles come from the locally built /skin/v2/error.min.css.
 */

// Optional here: a page that cannot find the shared project file still renders, it just does not report.
if (is_file(dirname(__FILE__) . '/../Include/PostHogProject.php')) {
    require_once dirname(__FILE__) . '/../Include/PostHogProject.php';
}

/**
 * getenv, then $_ENV, then $_SERVER. This file cannot load TelemetryService, which reads
 * environment values in that order. Empty and whitespace are absent.
 */
function standaloneEnvironmentValue($name)
{
    $value = getenv($name);
    if (!is_string($value)) {
        if (isset($_ENV[$name]) && is_string($_ENV[$name])) {
            $value = $_ENV[$name];
        } elseif (isset($_SERVER[$name]) && is_string($_SERVER[$name])) {
            $value = $_SERVER[$name];
        }
    }
    if (!is_string($value)) {
        return null;
    }
    $value = trim($value);

    return $value === '' ? null : $value;
}

function standaloneInstallProfile($root, $distinctId = null, $gitCheckout = null)
{
    if (getenv('CHURCHCRM_DISABLE_POSTHOG_TELEMETRY') === '1' || getenv('PHP_TEST_DISPOSABLE_DB') === '1') {
        return 'test';
    }
    if ($distinctId === 'dev-churchcrm-testing') {
        return 'test';
    }
    $isGit = $gitCheckout !== null ? (bool) $gitCheckout : file_exists(dirname($root) . '/.git');
    if ($isGit) {
        return 'test';
    }
    foreach (array('CI', 'CONTINUOUS_INTEGRATION') as $name) {
        $value = standaloneEnvironmentValue($name);
        // Empty, 0 and false are not a CI runner. Any other set value is.
        if ($value !== null && !in_array(strtolower($value), array('0', 'false'), true)) {
            return 'test';
        }
    }
    $hostParts = explode(':', isset($_SERVER['HTTP_HOST']) ? (string) $_SERVER['HTTP_HOST'] : '', 2);
    $host = strtolower($hostParts[0]);
    if ($host === 'softaculous.com' || (strlen($host) > 16 && substr($host, -16) === '.softaculous.com')) {
        return 'demo';
    }

    return 'production';
}

function standaloneUnconfiguredInstallId($root)
{
    $stat = @stat($root);
    if ($stat === false) {
        return null;
    }
    // Server-derived scope only, matching TelemetryService: device, inode and real path.
    // Request metadata (Host, script name, URI) must not mint extra daily markers.
    $realRoot = realpath($root);
    $scope = $realRoot === false ? $root : $realRoot;

    return 'install-' . substr(hash('sha256', $stat['dev'] . '|' . $stat['ino'] . '|' . $scope), 0, 32);
}

/** Docker or Podman from the runtime marker files, or null on a normal host. */
function standaloneContainer($inDocker = null, $inPodman = null)
{
    if ($inDocker === null) {
        $inDocker = is_file('/.dockerenv');
    }
    if ($inPodman === null) {
        $inPodman = is_file('/run/.containerenv');
    }
    if ($inDocker) {
        return 'docker';
    }
    if ($inPodman) {
        return 'podman';
    }

    return null;
}

function standaloneInstallFailureProperties($reason, $installProfile, $databaseErrorCode = null, $inDocker = null, $inPodman = null)
{
    $properties = array(
        'failure_reason' => $reason,
        'php_version' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
        'crm_version' => getChurchCRMVersion(),
        'install_profile' => $installProfile,
        '$lib' => 'churchcrm-php',
        '$geoip_disable' => true,
        '$process_person_profile' => false,
    );
    $installSource = standaloneEnvironmentValue('CHURCHCRM_INSTALL_SOURCE');
    if ($installSource !== null) {
        $properties['install_source'] = $installSource;
    }
    $container = standaloneContainer($inDocker, $inPodman);
    if ($container !== null) {
        $properties['container'] = $container;
    }
    if ($databaseErrorCode !== null) {
        $properties['database_error_code'] = (int) $databaseErrorCode;
    }

    return $properties;
}

/** Path of the marker this request created, or null when it was already claimed today or no folder can hold it. */
function standaloneClaimDailyMarker($directories, $name)
{
    foreach ($directories as $directory) {
        if (@file_exists($directory . '/' . $name)) {
            return null;
        }
    }
    foreach ($directories as $directory) {
        if (!@is_dir($directory) && !@mkdir($directory, 0700, true) && !@is_dir($directory)) {
            continue;
        }
        $marker = @fopen($directory . '/' . $name, 'x');
        if ($marker !== false) {
            fclose($marker);

            return $directory . '/' . $name;
        }
        if (@file_exists($directory . '/' . $name)) {
            return null;
        }
    }

    return null;
}

/**
 * Report that a blocking error page was shown, as a telemetry event.
 *
 * Pages on an install that never got configured (php_unsupported, config_invalid) report as
 * install_failed, like the setup wizard's failures. A database failure on a configured install
 * (any database_* reason, passed by Bootstrapper with the MySQL error number) reports as
 * database_failed instead, so the fleet counts never mix "never got in" with "was running,
 * now down".
 *
 * The page cannot load the autoloader, configuration or telemetry settings, so like install_failed in
 * TelemetryService this is sent at every level. Fixed reason codes only, once per UTC day, one second at
 * most, and every failure is swallowed: reporting must never change what the page shows.
 *
 * crm_version is read from composer.json. install_profile uses the same test, CI, git checkout,
 * development system ID and demo-host rules as TelemetryService::installProfile(). install_source is
 * the CHURCHCRM_INSTALL_SOURCE value an image or panel sets before bootstrap can record one, and
 * container is docker or podman when this process is inside a container.
 */
function standaloneReportInstallFailure($reason, $databaseErrorCode = null)
{
    if (!defined('POSTHOG_PROJECT_KEY')) {
        return false;
    }
    try {
        $root = dirname(dirname(__FILE__));
        $identity = @file_get_contents($root . '/Include/SystemID.php');
        if (is_string($identity) && preg_match("/'([A-Za-z0-9-]{1,64})'/", $identity, $match) === 1) {
            $distinctId = $match[1];
        } else {
            $distinctId = standaloneUnconfiguredInstallId($root);
            if ($distinctId === null) {
                return false;
            }
        }
        $installProfile = standaloneInstallProfile($root, $distinctId);
        if ($installProfile === 'test') {
            return false;
        }
        $properties = standaloneInstallFailureProperties($reason, $installProfile, $databaseErrorCode);
        $marker = standaloneClaimDailyMarker(
            array(sys_get_temp_dir() . '/churchcrm-telemetry', $root . '/Include/cache/telemetry'),
            sha1(gmdate('Y-m-d') . '|standalone|' . $distinctId . '|' . (isset($properties['crm_version']) ? $properties['crm_version'] : '') . '|' . $reason)
        );
        if ($marker === null) {
            return false;
        }

        // A configured install whose database broke is not an install failure.
        $event = strpos($reason, 'database_') === 0 ? 'database_failed' : 'install_failed';

        $payload = json_encode(array(
            'api_key' => POSTHOG_PROJECT_KEY,
            'event' => $event,
            'distinct_id' => $distinctId,
            'properties' => $properties,
        ));

        // Without ignore_errors a rejected response is false too, like a network error.
        $sent = @file_get_contents(POSTHOG_PROJECT_HOST . '/i/v0/e/?ip=0', false, stream_context_create(array('http' => array(
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\n",
            'content' => $payload,
            'timeout' => 1,
        )))) !== false;
        if (!$sent) {
            // Only the request that created the marker gets here, so another request's claim is never released.
            @unlink($marker);
        }

        return $sent;
    } catch (Exception $e) {
        return false;
    } catch (Throwable $e) {
        return false;
    }
}

// Without the gettext extension the English source text is shown. Pages call gettext() with a literal so the string enters the catalog.
if (!function_exists('gettext')) {
    function gettext($text)
    {
        return $text;
    }
}

/** Select a browser language using only the shipped locale metadata and catalog. */
function standaloneActivateLocale()
{
    $GLOBALS['standaloneLocale'] = array('locale' => 'en_US', 'isRTL' => false);
    // disable_functions can remove any of these with the extension still loaded.
    $callable = function_exists('textdomain') && function_exists('bindtextdomain') && function_exists('bind_textdomain_codeset') && function_exists('putenv');
    if (PHP_VERSION_ID < 70400 || !extension_loaded('gettext') || !$callable || !defined('LC_MESSAGES')) {
        return;
    }

    // A separate domain keeps English source text available even in a reused worker.
    textdomain('churchcrm-error-source');
    $localeRoot = dirname(__DIR__) . '/locale';
    $service = dirname(__DIR__) . '/ChurchCRM/Service/LocaleService.php';
    if (!is_file($service) || !is_readable($localeRoot . '/locales.json')) {
        return;
    }
    $locales = json_decode(@file_get_contents($localeRoot . '/locales.json'), true);
    if (!is_array($locales)) {
        return;
    }
    try {
        require_once $service;
        $locale = LocaleService::preferredLocale(
            isset($_SERVER['HTTP_ACCEPT_LANGUAGE']) ? $_SERVER['HTTP_ACCEPT_LANGUAGE'] : '',
            $locales
        );
    } catch (\Throwable $e) {
        return;
    }
    if ($locale !== null && is_readable($localeRoot . '/textdomain/' . $locale . '/LC_MESSAGES/messages.mo')) {
        $messagesLocale = setlocale(LC_MESSAGES, $locale . '.UTF-8', $locale . '.utf8', $locale);
        if ($messagesLocale === false) {
            // GNU gettext can use LANGUAGE with an installed non-C message locale.
            $messagesLocale = setlocale(LC_MESSAGES, 'en_US.UTF-8', 'en_US.utf8', 'en_GB.UTF-8', 'en_GB.utf8');
        }
        if ($messagesLocale !== false) {
            putenv('LC_ALL');
            putenv('LC_MESSAGES=' . $messagesLocale);
            putenv('LANGUAGE=' . $locale);
            bindtextdomain('messages', $localeRoot . '/textdomain');
            bind_textdomain_codeset('messages', 'UTF-8');
            textdomain('messages');
            $GLOBALS['standaloneLocale'] = array('locale' => $locale, 'isRTL' => LocaleService::isRightToLeft($locale, $locales));
            return;
        }
    }
}

function standaloneEscape($text)
{
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}

/**
 * Content-Security-Policy and framing headers for a standalone page. The layout loads only its own
 * scripts, styles and images, so the policy is fixed: no autoloader, configuration or plugins needed.
 * Skipped when a header is already on the response.
 */
function standaloneSendSecurityHeaders($rootPath)
{
    if (headers_sent()) {
        return;
    }
    foreach (headers_list() as $sent) {
        if (stripos($sent, 'Content-Security-Policy') === 0) {
            return;
        }
    }
    header('Content-Security-Policy: default-src \'self\'; script-src \'self\'; object-src \'none\'; style-src \'self\'; '
        . 'img-src \'self\' data:; font-src \'self\' data:; base-uri \'self\'; form-action \'self\'; frame-ancestors \'self\'; '
        . 'report-uri ' . $rootPath . '/api/public/csp-report');
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
}

/**
 * Install root path ('' or '/churchcrm') for a page served from a first-level
 * folder such as /errors, /setup or /session.
 */
function standaloneRootPath()
{
    $scriptName = str_replace('\\', '/', isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '/errors/index.php');
    $rootPath = rtrim(str_replace('\\', '/', dirname(dirname($scriptName))), '/.');
    if ($rootPath !== '') {
        return $rootPath;
    }

    // Some hosts drop the install folder from SCRIPT_NAME; REQUEST_URI still has it.
    $folder = '/' . basename(dirname($scriptName)) . '/';
    $requestPath = (string) parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '', PHP_URL_PATH);
    $position = strpos($requestPath . '/', $folder);

    $prefix = $folder !== '//' && $position > 0 ? preg_replace('#/+#', '/', substr($requestPath, 0, $position)) : '';

    return preg_match('#^(/[A-Za-z0-9._~-]+)+$#', $prefix) === 1 ? $prefix : '';
}

/**
 * ChurchCRM version from composer.json (single source of truth for app version)
 */
function getChurchCRMVersion()
{
    $composerFile = __DIR__ . '/../composer.json';
    if (file_exists($composerFile)) {
        $composer = json_decode(@file_get_contents($composerFile), true);
        if (is_array($composer) && !empty($composer['version'])) {
            return $composer['version'];
        }
    }
    return 'Unknown';
}

function getServerInfo()
{
    return [
        'PHP Version' => phpversion(),
        'PHP SAPI' => php_sapi_name(),
        'Server Software' => isset($_SERVER['SERVER_SOFTWARE']) ? $_SERVER['SERVER_SOFTWARE'] : 'Unknown',
        'OS' => function_exists('php_uname') ? php_uname('s') . ' ' . php_uname('r') : 'Unknown',
        'Memory Limit' => ini_get('memory_limit'),
    ];
}

/**
 * The installation's system ID from Include/SystemID.php, or null before it exists. A church can share it, and
 * the project reads the rest of the installation's details from PostHog by it.
 */
function standaloneSystemId()
{
    $identity = @file_get_contents(dirname(__DIR__) . '/Include/SystemID.php');
    if (is_string($identity) && preg_match("/'([A-Za-z0-9-]{1,64})'/", $identity, $match) === 1) {
        return $match[1];
    }

    return null;
}

/**
 * The issue is public: remove this installation's address, host names, install path and IP addresses.
 */
function standaloneScrubForIssue($text)
{
    $known = array();
    foreach (array(isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '', isset($_SERVER['SERVER_NAME']) ? $_SERVER['SERVER_NAME'] : '', function_exists('php_uname') ? php_uname('n') : '') as $host) {
        $parts = explode(':', (string) $host, 2);
        if (strlen($parts[0]) > 3) {
            $known[$parts[0]] = '[host]';
        }
    }
    $root = realpath(dirname(__FILE__) . '/..');
    if ($root !== false && strlen($root) > 1) {
        $known = array($root => '[path]') + $known;
    }
    $text = preg_replace('#\b[a-z][a-z0-9+.-]*://[^\s\'"<>]+#i', '[url]', (string) $text);

    return preg_replace('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '[ip]', strtr($text, $known));
}

/**
 * Markdown body for a prefilled GitHub issue. Pages add their own sections
 * before the server information.
 */
function buildGitHubIssueBody($title, $customSections = '', $includeServerInfo = true)
{
    $body = "## $title\n\n";

    $systemId = standaloneSystemId();
    if ($systemId !== null) {
        $body .= "**System ID:** `$systemId`\n\n";
    }

    if (!empty($customSections)) {
        $body .= $customSections . "\n\n";
    }

    if ($includeServerInfo) {
        $body .= "### System Information\n\n";
        foreach (getServerInfo() as $key => $value) {
            $body .= "- **$key:** `" . str_replace('`', '\\`', (string) $value) . "`\n";
        }
    }

    return standaloneScrubForIssue($body);
}

/**
 * Open the standalone document, through the opening <body>. theme.min.js
 * follows the browser's light/dark preference before first paint.
 *
 * @param string $rootPath  install root path ('' or '/churchcrm')
 * @param string $title     document title (plain text)
 * @param string $bodyClass extra classes for <body>
 * @param int    $refreshSeconds reload the page after this many seconds; 0 never
 */
function renderStandaloneHeader($rootPath, $title, $bodyClass = '', $refreshSeconds = 0)
{
    $skin = $rootPath . '/skin/v2/';
    standaloneSendSecurityHeaders($rootPath);
    global $localeInfo, $standaloneLocale;
    $language = isset($standaloneLocale) ? $standaloneLocale['locale'] : (isset($localeInfo) ? $localeInfo->getLocale() : 'en_US');
    $rtl = isset($standaloneLocale) ? $standaloneLocale['isRTL'] : (isset($localeInfo) && $localeInfo->isRTL());
    $language = $language === 'en_US' ? 'en' : str_replace('_', '-', $language);
    ?>
<!DOCTYPE html>
<html lang="<?= standaloneEscape($language) ?>" dir="<?= $rtl ? 'rtl' : 'ltr' ?>" data-theme-mode="auto">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <?php if ($refreshSeconds > 0) { ?>
    <meta http-equiv="refresh" content="<?= (int) $refreshSeconds ?>">
    <?php } ?>
    <title><?= standaloneEscape($title) ?></title>
    <link rel="icon" href="<?= standaloneEscape($rootPath . '/favicon.ico') ?>" type="image/x-icon">
    <script src="<?= standaloneEscape($skin . 'theme.min.js') ?>"></script>
    <link rel="stylesheet" href="<?= standaloneEscape($skin . 'error.min.css') ?>">
</head>
<body class="<?= standaloneEscape(trim('standalone-page ' . $bodyClass)) ?>">
    <?php
}

/**
 * Help links under the card. Fixed addresses, so they work with no configuration.
 */
function renderStandaloneLinks()
{
    $links = array(
        array('https://docs.churchcrm.io/', gettext('Documentation')),
        array('https://github.com/ChurchCRM/CRM/issues', gettext('Support')),
        array('https://github.com/ChurchCRM/CRM', 'GitHub'),
        array('https://discord.gg/tuWyFzj3Nj', 'Discord'),
    );
    ?>
    <nav class="standalone-links d-flex justify-content-center gap-3 flex-wrap mt-3 pb-4 small" aria-label="ChurchCRM help">
        <?php foreach ($links as $link) { ?>
            <a href="<?= standaloneEscape($link[0]) ?>" class="link-secondary" target="_blank" rel="noopener noreferrer"><?= standaloneEscape($link[1]) ?></a>
        <?php } ?>
    </nav>
    <?php
}

function renderStandaloneFooter()
{
    ?>
</body>
</html>
    <?php
}

/**
 * The ChurchCRM mark in the colours for the current theme.
 */
function renderStandaloneBrand($rootPath)
{
    ?>
            <div class="text-center mb-4">
                <img src="<?= standaloneEscape($rootPath . '/Images/churchcrm-symbol-ink-blue.svg') ?>" alt="ChurchCRM" class="standalone-brand hide-theme-dark">
                <img src="<?= standaloneEscape($rootPath . '/Images/churchcrm-symbol-paper-blue.svg') ?>" alt="ChurchCRM" class="standalone-brand hide-theme-light">
            </div>
    <?php
}

function standaloneLoggingDocsUrl()
{
    return 'https://docs.churchcrm.io/administration/logging-and-diagnostics';
}

/**
 * Render a complete error page through the standalone layout.
 *
 * @param string $rootPath  install root path ('' or '/churchcrm')
 * @param string $title     page title (plain text)
 * @param string $icon      decorative icon shown above the title
 * @param string $variant   Tabler colour for the status bar: danger, warning or secondary
 * @param string $content   HTML built by the page, with request values already escaped
 * @param string $issueBody Markdown body for the prefilled GitHub issue
 * @param int    $refreshSeconds seconds between reloads, 0 disables refresh
 */
function renderErrorPage($rootPath, $title, $icon, $variant, $content, $issueBody, $refreshSeconds = 0)
{
    $issueUrl = 'https://github.com/ChurchCRM/CRM/issues/new?title=' . rawurlencode('[Error] ' . $title)
        . '&body=' . rawurlencode($issueBody);

    renderStandaloneHeader($rootPath, $title, '', $refreshSeconds);
    ?>
    <main id="main-content" class="page page-center">
        <div class="container container-tight py-4">
            <?php renderStandaloneBrand($rootPath); ?>
            <div class="card card-md">
                <div class="card-status-top bg-<?= standaloneEscape($variant) ?>"></div>
                <div class="card-body">
                    <div class="text-center mb-3">
                        <div class="standalone-icon mb-2" aria-hidden="true"><?= standaloneEscape($icon) ?></div>
                        <h1 class="h2 mb-0"><?= standaloneEscape($title) ?></h1>
                    </div>
                    <?= $content ?>
                    <?php $systemId = standaloneSystemId(); ?>
                    <?php if ($systemId !== null) { ?>
                    <p class="text-secondary small mt-3 mb-0">
                        <?= standaloneEscape(gettext('System ID')) ?>: <code class="small text-break"><?= standaloneEscape($systemId) ?></code>
                    </p>
                    <?php } ?>
                    <p class="text-secondary small mt-3 mb-0">
                        <?= standaloneEscape(gettext('The ChurchCRM log records the specific reason. Remove names before you share it.')) ?>
                        <a href="<?= standaloneEscape(standaloneLoggingDocsUrl()) ?>" target="_blank" rel="noopener noreferrer"><?= standaloneEscape(gettext('How to find the log')) ?></a>
                    </p>
                </div>
                <div class="card-footer">
                    <div class="d-flex gap-2 flex-wrap">
                        <a href="<?= standaloneEscape($rootPath . '/') ?>" class="btn btn-primary flex-grow-1"><?= standaloneEscape(gettext('Return Home')) ?></a>
                        <a href="<?= standaloneEscape($issueUrl) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-outline-secondary flex-grow-1"><?= standaloneEscape(gettext('Report Issue')) ?></a>
                    </div>
                </div>
            </div>
            <?php renderStandaloneLinks(); ?>
        </div>
    </main>
    <?php
    renderStandaloneFooter();
}

/**
 * The wait page shown while the database is being rebuilt. The church's language
 * lives in that database, so the text may be in English.
 *
 * @param string    $rootPath       install root path ('' or '/churchcrm')
 * @param int       $refreshSeconds seconds between reloads
 * @param bool|null $installStalled null during a rebuild; for an unfinished install,
 *                                  whether the wait is long enough to offer help
 */
function renderGettingReadyPage($rootPath, $refreshSeconds, $installStalled = null)
{
    $title = $installStalled === null ? gettext('ChurchCRM is getting ready') : gettext('Installation in progress');
    $message = $installStalled
        ? gettext('Still waiting? Ask your host to check the ChurchCRM log and the database permissions.')
        : gettext('This takes a moment. This page will continue on its own.');

    renderStandaloneHeader($rootPath, $title, '', $refreshSeconds);
    ?>
    <main id="main-content" class="page page-center">
        <div class="container container-tight py-4">
            <?php renderStandaloneBrand($rootPath); ?>
            <div class="card card-md" id="getting-ready">
                <div class="card-status-top bg-primary"></div>
                <div class="card-body text-center py-4" role="status">
                    <div class="spinner-border text-primary mb-3" aria-hidden="true"></div>
                    <h1 class="h2"><?= standaloneEscape($title) ?></h1>
                    <p class="text-secondary mb-0"><?= standaloneEscape($message) ?></p>
                    <?php if ($installStalled) { ?>
                        <p class="mt-2 mb-0">
                            <a href="<?= standaloneEscape(standaloneLoggingDocsUrl()) ?>" target="_blank" rel="noopener noreferrer"><?= standaloneEscape(gettext('How to find the log')) ?></a>
                        </p>
                    <?php } ?>
                </div>
                <?php if ($installStalled !== null) { ?>
                    <div class="card-footer">
                        <div class="d-flex gap-2 flex-wrap">
                            <a href="" id="refresh-page" class="btn btn-primary flex-grow-1"><?= standaloneEscape(gettext('Refresh')) ?></a>
                            <?php if ($installStalled) {
                                $issueUrl = 'https://github.com/ChurchCRM/CRM/issues/new?title=' . rawurlencode('[Error] ' . $title)
                                    . '&body=' . rawurlencode(buildGitHubIssueBody($title, '### ' . $title)); ?>
                                <a href="<?= standaloneEscape($issueUrl) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-outline-secondary flex-grow-1"><?= standaloneEscape(gettext('Report Issue')) ?></a>
                            <?php } ?>
                        </div>
                    </div>
                <?php } ?>
            </div>
        </div>
    </main>
    <?php
    renderStandaloneFooter();
}
