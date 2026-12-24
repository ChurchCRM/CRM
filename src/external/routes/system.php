<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Backup\BackupDownloader;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\CutoverWizard;
use ChurchCRM\Service\DatabaseVersionService;
use ChurchCRM\Service\InstallSetupService;
use ChurchCRM\Service\RoleCutover;
use ChurchCRM\Service\RoleCutoverException;
use ChurchCRM\Service\TelemetryService;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Utils\LoggerUtils;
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
                'errorMessage' => null,
                'databaseNotice' => null,
                'blockedMessage' => $blockedMessage,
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
            unset($_SESSION[InstallSetupService::CHURCHINFO_MOVE_SESSION_KEY], $_SESSION['dbUpgradePending'], $_SESSION[RoleCutover::SESSION_ID], $_SESSION[RoleCutover::SESSION_BACKUP]);
            if (AuthenticationManager::validateUserSessionIsActive(false)) {
                AuthenticationManager::endSession(true);
            }
            $response = $response->withHeader('Cache-Control', 'no-store');
            return $renderer->render($response, 'churchinfo-move-complete.php', ['counts' => $counts]);
        }

        if (!empty($_SESSION['dbUpgradeHeld']) && !version_compare($softwareVersion, $dbVersion, '>')) {
            unset($_SESSION['dbUpgradeHeld']);
        }

        if (empty($errorMessage) && !empty($_SESSION['dbUpgradeHeld'])) {
            $wizard = new CutoverWizard();
            $heldError = $_SESSION[CutoverWizard::ERROR_KEY] ?? null;
            unset($_SESSION[CutoverWizard::ERROR_KEY]);
            $actor = $wizard->actorMayRun(false);
            $backupReady = $actor && $wizard->sameSessionBackup();
            $downloadName = $_SESSION[CutoverWizard::FILE_KEY] ?? '';
            $response = $response->withHeader('Cache-Control', 'no-store');

            return $renderer->render($response, 'system-cutover-maintenance.php', [
                'sRootPath' => SystemURLs::getRootPath(),
                'actor' => $actor,
                'signedIn' => $actor || AuthenticationManager::validateUserSessionIsActive(false),
                'backupReady' => $backupReady,
                'downloadName' => is_string($downloadName) ? basename($downloadName) : '',
                'errorMessage' => is_string($heldError) ? $heldError : null,
            ]);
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

        try {
            TelemetryService::captureVersionMismatch($dbVersion, empty($errorMessage) ? 'database_newer' : 'upgrade_failed');
        } catch (\Throwable) {
            // Reporting must never hide this page.
        }

        $pageArgs = [
            'sRootPath' => SystemURLs::getRootPath(),
            'sPageTitle' => gettext('Version Mismatch'),
            'dbVersion' => $dbVersion,
            'softwareVersion' => $softwareVersion,
            'errorMessage' => $errorMessage,
            'databaseNotice' => $errorMessage ? DatabaseVersionService::getSecurityRiskMessage() : null,
        ];
        return $renderer->render($response, 'system-db-update.php', $pageArgs);
    });

    $redirectToWizard = static function (Response $response): Response {
        return $response
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Location', SystemURLs::getRootPath() . '/external/system/db-upgrade')
            ->withStatus(303);
    };

    $group->post('/db-upgrade/backup', function (Request $request, Response $response) use ($redirectToWizard): Response {
        if (empty($_SESSION['dbUpgradeHeld'])) {
            return $response->withHeader('Location', SystemURLs::getRootPath() . '/')->withStatus(303);
        }
        try {
            (new CutoverWizard())->takeBackup();
        } catch (RoleCutoverException $e) {
            $_SESSION[CutoverWizard::ERROR_KEY] = $e->getMessage();
        } catch (\Throwable $e) {
            LoggerUtils::getAppLogger()->error('Cutover backup failed: ' . $e->getMessage(), ['exception' => $e]);
            $_SESSION[CutoverWizard::ERROR_KEY] = gettext('Backup failed');
        }

        return $redirectToWizard($response);
    })->add(new CSRFMiddleware());

    $group->post('/db-upgrade/finish', function (Request $request, Response $response) use ($redirectToWizard): Response {
        if (empty($_SESSION['dbUpgradeHeld'])) {
            return $response->withHeader('Location', SystemURLs::getRootPath() . '/')->withStatus(303);
        }
        try {
            (new CutoverWizard())->run();
        } catch (RoleCutoverException $e) {
            $_SESSION[CutoverWizard::ERROR_KEY] = $e->getMessage();

            return $redirectToWizard($response);
        } catch (\Throwable $e) {
            LoggerUtils::getAppLogger()->error('Cutover finish failed: ' . $e->getMessage(), ['exception' => $e]);
            $_SESSION[CutoverWizard::ERROR_KEY] = gettext('An automatic database upgrade was attempted but failed. Please check the server logs or contact your system administrator.');

            return $redirectToWizard($response);
        }

        // A ChurchInfo move still owes its importer the imported record counts.
        // The progress page renders that report and then drops the move marker.
        if (!empty($_SESSION[InstallSetupService::CHURCHINFO_MOVE_SESSION_KEY])) {
            return $redirectToWizard($response);
        }

        return $response
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Location', SystemURLs::getRootPath() . '/session/end')
            ->withStatus(303);
    })->add(new CSRFMiddleware());

    $group->get('/db-upgrade/download/{filename}', function (Request $request, Response $response, array $args) use ($redirectToWizard): Response {
        if (empty($_SESSION['dbUpgradeHeld'])) {
            return $response->withHeader('Location', SystemURLs::getRootPath() . '/')->withStatus(303);
        }
        $filename = basename((string) ($args['filename'] ?? ''));
        $expected = $_SESSION[CutoverWizard::FILE_KEY] ?? '';
        if (!(new CutoverWizard())->actorMayRun(false) || !is_string($expected) || $expected === '' || $filename !== $expected) {
            $_SESSION[CutoverWizard::ERROR_KEY] = gettext('An administrator has to finish this upgrade before anyone can continue.');

            return $redirectToWizard($response);
        }
        try {
            BackupDownloader::downloadBackup($filename);

            return $response->withHeader('Cache-Control', 'no-store');
        } catch (\Throwable $e) {
            LoggerUtils::getAppLogger()->error('Cutover backup download failed: ' . $e->getMessage(), ['exception' => $e]);
            $_SESSION[CutoverWizard::ERROR_KEY] = gettext('Backup failed');

            return $redirectToWizard($response);
        }
    });
});
