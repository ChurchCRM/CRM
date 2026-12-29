<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\DatabaseVersionService;
use ChurchCRM\Service\InstallSetupService;
use ChurchCRM\Service\TelemetryService;
use ChurchCRM\Utils\RedirectUtils;
use ChurchCRM\Utils\VersionUtils;
use Slim\Routing\RouteCollectorProxy;
use Slim\Views\PhpRenderer;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

// The interim "limited access" landing is retired: a self-service login now
// lands in the Member Portal (#9863, design §2.2), and MP8 (#9869) deleted the
// template this route used to render. The route itself stays — permanently — so
// links in old emails and bookmarks keep working.
$app->get('/limited-access', function (Request $request, Response $response): Response {
    return $response
        ->withStatus(302)
        ->withHeader('Location', SystemURLs::getRootPath() . '/portal/');
});

 $app->group('/system', function (RouteCollectorProxy $group): void {
    $renderer = new PhpRenderer(__DIR__ . '/../templates/');

    $group->get('/db-upgrade', function (Request $request, Response $response, array $args) use ($renderer): Response {
        // Check for auto-upgrade error stored in session by Bootstrapper
        $errorMessage = null;
        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }
        $blockedMessage = $_SESSION['dbUpgradeBlocked'] ?? null;
        if (!empty($_SESSION['dbUpgradeError'])) {
            $errorMessage = $_SESSION['dbUpgradeError'];
        }
        $showVersions = false;
        try {
            $showVersions = AuthenticationManager::validateUserSessionIsActive(false);
        } catch (\Throwable) {
            $showVersions = false;
        }
        if (is_string($blockedMessage) && $blockedMessage !== '') {
            try {
                $dbVersion = VersionUtils::getDBVersion();
            } catch (\Throwable) {
                $dbVersion = '';
            }
            try {
                $softwareVersion = VersionUtils::getInstalledVersion();
            } catch (\Throwable) {
                $softwareVersion = '';
            }

            return $renderer->render($response, 'system-db-update.php', [
                'sRootPath' => SystemURLs::getRootPath(),
                'sPageTitle' => gettext('Database below the minimum'),
                'dbVersion' => $dbVersion,
                'softwareVersion' => $softwareVersion,
                'showVersions' => $showVersions,
                'errorMessage' => null,
                'databaseNotice' => null,
                'blockedMessage' => $blockedMessage,
            ]);
        }
        if (!empty($_SESSION['dbRestoreUndone'])) {
            if (RedirectUtils::isPageNavigation()) {
                unset($_SESSION['dbRestoreUndone']);
            }

            return $renderer->render($response->withHeader('Cache-Control', 'no-store'), 'system-db-update.php', [
                'sRootPath' => SystemURLs::getRootPath(),
                'sPageTitle' => gettext('Restore Undone'),
                'dbVersion' => VersionUtils::getDBVersion(),
                'softwareVersion' => VersionUtils::getInstalledVersion(),
                'showVersions' => $showVersions,
                'errorMessage' => null,
                'databaseNotice' => null,
                'restoreUndone' => true,
            ]);
        }
        if (!empty($_SESSION['dbUpgradeError'])) {
            $errorMessage = $_SESSION['dbUpgradeError'];
            // Preserve the failure until an administrator repairs it; avoid automatic retry loops.
            unset($_SESSION['dbUpgradePending']);
        }

        $dbVersion = VersionUtils::getDBVersion();
        $softwareVersion = VersionUtils::getInstalledVersion();

        if (empty($errorMessage) && $softwareVersion === $dbVersion && !empty($_SESSION[InstallSetupService::CHURCHINFO_MOVE_SESSION_KEY])) {
            $counts = InstallSetupService::getChurchInfoMoveCounts();
            unset($_SESSION[InstallSetupService::CHURCHINFO_MOVE_SESSION_KEY], $_SESSION['dbUpgradePending']);
            return $renderer->render($response, 'churchinfo-move-complete.php', ['counts' => $counts]);
        }

        if (empty($errorMessage) && !empty($_SESSION['dbUpgradePending']) && version_compare($softwareVersion, $dbVersion, '>')) {
            $response = $response->withHeader('Cache-Control', 'no-store')
                ->withHeader('Refresh', '1; url=' . SystemURLs::getRootPath() . '/external/system/db-upgrade');
            return $renderer->render($response, 'system-db-progress.php', ['sRootPath' => SystemURLs::getRootPath()]);
        }
        if (empty($errorMessage) && !empty($_SESSION['dbUpgradePending']) && $softwareVersion === $dbVersion) {
            unset($_SESSION['dbUpgradePending']);
            return $response->withHeader('Location', SystemURLs::getRootPath() . '/session/end')->withStatus(303);
        }

        // Issue 3 fix: if versions match and no upgrade error, there is nothing to show here.
        // Redirect to root so a direct visit to this URL is not misleading.
        if (empty($errorMessage) && version_compare($softwareVersion, $dbVersion, '>=')) {
            return $response->withHeader('Location', SystemURLs::getRootPath() . '/')->withStatus(302);
        }

        if (empty($errorMessage)) {
            try {
                TelemetryService::captureVersionMismatch($dbVersion);
            } catch (\Throwable) {
                // Reporting must never hide this page.
            }
        }

        $pageArgs = [
            'sRootPath' => SystemURLs::getRootPath(),
            'sPageTitle' => gettext('Version Mismatch'),
            'dbVersion' => $dbVersion,
            'softwareVersion' => $softwareVersion,
            'showVersions' => $showVersions,
            'errorMessage' => $errorMessage,
            'databaseNotice' => $errorMessage ? DatabaseVersionService::getSecurityRiskMessage() : null,
        ];
        return $renderer->render($response, 'system-db-update.php', $pageArgs);
    });
});
