<?php

// Derive install prefix from SCRIPT_NAME — works for root and nested subdir installs.
// Computed before any redirect or autoloader check so error pages and redirects
// below all resolve correctly.
//   /churchcrm/index.php  →  dirname → /churchcrm
//   /index.php            →  dirname → /  → ''
$_idx_script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '/index.php');
$_idx_root   = dirname($_idx_script);
if ($_idx_root === '/' || $_idx_root === '.') {
    $_idx_root = '';
}

// Show a friendly page instead of a blank fatal when the upload is missing vendor/.
if (!is_file(__DIR__ . '/vendor/autoload.php')) {
    $errorRootPath = $_idx_root;
    require __DIR__ . '/errors/missing-vendor.php';
    exit;
}

// Load composer autoloader first so we can use VersionUtils utility
require_once __DIR__ . '/vendor/autoload.php';

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Portal\Auth\PortalSessionStore;
use ChurchCRM\Service\MemberSignInSettingsService;
use ChurchCRM\Service\TelemetryService;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\PathUtils;
use ChurchCRM\Utils\RedirectUtils;
use ChurchCRM\Utils\VersionUtils;
use ChurchCRM\Service\DashboardLandingService;

// Get required PHP version from composer.json (single source of truth)
// Throws RuntimeException if system state cannot be determined
try {
    $requiredPhp = VersionUtils::getRequiredPhpVersion();
} catch (\RuntimeException $e) {
    error_log('ChurchCRM configuration error: ' . $e->getMessage());
    require_once __DIR__ . '/errors/template.php';
    standaloneReportInstallFailure('config_invalid');
    header("Location: {$_idx_root}/errors/config-error.php");
    exit;
}

$phpVersion = phpversion();
if (version_compare($phpVersion, $requiredPhp, '<')) {
    header("Location: {$_idx_root}/errors/php-error.php");
    exit;
}

if (file_exists(__DIR__ . '/Include/Config.php')) {
    require_once __DIR__ . '/Include/Config.php';
} else {
    header("Location: {$_idx_root}/setup");
    exit;
}

// Get the current request path with query string stripped.
$_idx_requestPath = strtok($_SERVER['REQUEST_URI'], '?');
// Strip the install-root prefix to derive the app-relative path.
$_idx_rootPrefix = SystemURLs::getRootPath() . '/';
$shortName = str_starts_with($_idx_requestPath, $_idx_rootPrefix)
    ? substr($_idx_requestPath, strlen($_idx_rootPrefix))
    : substr($_idx_requestPath, 1);

if ('/' . $shortName === DashboardLandingService::ENTRY_PATH && in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
    if (AuthenticationManager::validateUserSessionIsActive(false)) {
        DashboardLandingService::redirect(AuthenticationManager::getCurrentUser());
    }
    RedirectUtils::redirect('/session');
}

$_idx_isWebRoot = $shortName === '' || strtolower($shortName) === 'index.php';
$_idx_safeShortPath = PathUtils::resolveSafeRequirePath($shortName);

// The web root: a member session goes to the portal. Signed out, it goes where
// sWebRootLanding points while member sign-in is on, and otherwise to the chooser
// at /session/, which sends a single door straight there.
if ($_idx_isWebRoot && !AuthenticationManager::validateUserSessionIsActive(false)) {
    if (PortalSessionStore::has()) {
        RedirectUtils::redirect('portal/');
    }
    RedirectUtils::redirect(match (MemberSignInSettingsService::webRootLanding()) {
        MemberSignInSettingsService::WEB_ROOT_PORTAL => 'portal/login',
        MemberSignInSettingsService::WEB_ROOT_STAFF => 'session/begin',
        default => 'session/',
    });
}

// Only a real page is remembered for after sign-in.
AuthenticationManager::ensureAuthentication($_idx_safeShortPath !== null);

// On a fresh install (sChurchName empty), redirect admin users to complete setup.
if (empty(SystemConfig::getValue('sChurchName'))) {
    try {
        $currentUser = AuthenticationManager::getCurrentUser();
        if ($currentUser->isAdmin()) {
            RedirectUtils::redirect('admin/system/church-info');
        }
    } catch (\Throwable) {
        // ensureAuthentication() above should have handled any auth failure;
        // swallow here to avoid a 500 on edge-case provider errors.
    }
}

if ($_idx_isWebRoot) {
    DashboardLandingService::redirect();
} elseif ($_idx_safeShortPath !== null) {
    require $_idx_safeShortPath;
} elseif (in_array(strtolower(pathinfo($shortName, PATHINFO_EXTENSION)), ['js', 'css'], true)) {
    // Missing static asset (e.g. a stale webpack chunk hash after a deploy) —
    // bare 404, no need for a full error page.
    http_response_code(404);
    exit;
} elseif (AuthenticationManager::validateUserSessionIsActive(false)) {
    // A signed-in user keeps the application header and menu on an unknown page.
    TelemetryService::captureNotFound('/' . $shortName, (string) ($_SERVER['HTTP_REFERER'] ?? ''));
    http_response_code(404);
    $sPageTitle = gettext('Page Not Found');
    require __DIR__ . '/Include/Header.php';
    $code = 404;
    $title = gettext('Page Not Found');
    $message = SlimUtils::notFoundMessage();
    require __DIR__ . '/v2/templates/common/error-page.php';
    require __DIR__ . '/Include/Footer.php';
} else {
    // Signed out: the self-contained page needs no Header/Footer or session/DB state.
    TelemetryService::captureNotFound('/' . $shortName, (string) ($_SERVER['HTTP_REFERER'] ?? ''));
    RedirectUtils::redirect('errors/not-found.php?path=' . rawurlencode($shortName));
}
