<?php

use ChurchCRM\Backup\BackupDownloader;
use ChurchCRM\Backup\BackupJob;
use ChurchCRM\Backup\BackupType;
use ChurchCRM\Backup\RestoreJob;
use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Authentication\AuthenticationProviders\LocalAuthentication;
use ChurchCRM\Plugin\PluginManager;
use ChurchCRM\Plugins\ExternalBackup\ExternalBackupPlugin;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\Middleware\Request\Auth\BackupRestoreRoleAuthMiddleware;
use ChurchCRM\Service\OwnerService;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\SchemaRebuildLock;
use ChurchCRM\Utils\SetupOwner;
use ChurchCRM\Utils\CsvExporter;
use ChurchCRM\Utils\LoggerUtils;
use Propel\Runtime\Propel;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Routing\RouteCollectorProxy;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\PhotoStorageService;
use ChurchCRM\Service\TelemetryService;
use ChurchCRM\Service\InstallSetupService;
use ChurchCRM\model\ChurchCRM\PersonQuery;

$app->group('/api/database', function (RouteCollectorProxy $group): void {

    /**
     * @OA\Get(
     *     path="/api/database/people/export/chmeetings",
     *     summary="Export all people as a ChMeetings-compatible CSV file (export.people required)",
     *     tags={"Admin"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Response(response=200, description="CSV file download with person data in ChMeetings format")
     * )
     */
    $group->get('/people/export/chmeetings', 'exportChMeetings');

    /**
     * @OA\Delete(
     *     path="/api/database/reset",
     *     summary="Drop all database tables and views, clear uploaded images, and destroy the session (Admin role required)",
     *     description="This operation is irreversible. After reset the session is destroyed; the person who ran it signs back in with the same user name and password, as the Owner.",
     *     tags={"Admin"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Response(response=200, description="Database reset completed",
     *         @OA\JsonContent(
     *             @OA\Property(property="success", type="boolean"),
     *             @OA\Property(property="msg", type="string"),
     *             @OA\Property(property="dropped", type="integer"),
     *             @OA\Property(property="signInUserName", type="string")
     *         )
     *     ),
     *     @OA\Response(response=403, description="Admin role required"),
     *     @OA\Response(response=500, description="Database reset failed")
     * )
     */
    /**
     * Reset database - drops all tables and views
     * This operation is irreversible and ends the current session
     */
    $group->post('/backup', function (Request $request, Response $response, array $args): Response {
        try {
            $input = $request->getParsedBody();
            $BaseName = preg_replace('/[^a-zA-Z0-9\-_]/', '', SystemConfig::getValue('sChurchName')) . '-' . date(SystemConfig::getValue('sDateFilenameFormat'));
            $BackupType = $input['BackupType'];
            $Backup = new BackupJob($BaseName, $BackupType);
            $Backup->execute();

            return SlimUtils::renderJSON(
                $response,
                json_decode(
                    json_encode(
                        $Backup,
                        JSON_THROW_ON_ERROR
                    ),
                    (bool) JSON_OBJECT_AS_ARRAY,
                    512,
                    JSON_THROW_ON_ERROR
                )
            );
        } catch (\Throwable $e) {
            $status = $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 500;
            return SlimUtils::renderErrorJSON($response, $status === 409 ? gettext('Another database rebuild is already running. Try again shortly.') : gettext('Backup failed'), [], $status, $e, $request);
        }
    })->add(new BackupRestoreRoleAuthMiddleware());

    $group->post('/backupRemote', function (Request $request, Response $response, array $args): Response {
        if (!PluginManager::isPluginActive('external-backup')) {
            return SlimUtils::renderErrorJSON($response, gettext('External Backup plugin is not enabled. Please enable and configure it in Plugin Management.'), [], 400);
        }

        /** @var ExternalBackupPlugin|null $plugin */
        $plugin = PluginManager::getPlugin('external-backup');
        if ($plugin === null || !$plugin->isConfigured()) {
            return SlimUtils::renderErrorJSON($response, gettext('External Backup plugin is not configured. Please configure WebDAV settings in the plugin.'), [], 400);
        }

        $input = $request->getParsedBody();
        $backupType = $input['BackupType'] ?? BackupType::FULL_BACKUP;

        try {
            $result = $plugin->executeManualBackup($backupType);

            return SlimUtils::renderJSON($response, ['copyStatus' => $result]);
        } catch (\Throwable $e) {
            $status = $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 500;
            return SlimUtils::renderErrorJSON($response, gettext('Remote backup failed'), [], $status, $e, $request);
        }
    })->add(new BackupRestoreRoleAuthMiddleware());

    $restore = function (Request $request, Response $response): Response {
        $isChurchInfoMove = $request->getAttribute('churchInfoMove', false);
        $signInAgain = false;
        try {
            // Constructing the job stages the upload, so a refused request must not get that far.
            $RestoreJob = SchemaRebuildLock::run(function () use ($isChurchInfoMove, &$signInAgain): RestoreJob {
                if ($isChurchInfoMove) {
                    if (!(AuthenticationManager::getAuthenticationProvider() instanceof LocalAuthentication)) {
                        throw new \RuntimeException(gettext('Log in to ChurchCRM as an administrator'), 403);
                    }
                    if (!InstallSetupService::canMoveFromChurchInfo()) {
                        throw new \RuntimeException(gettext('You can only move from ChurchInfo during setup, before adding church data.'), 409);
                    }
                }
                $job = new RestoreJob();
                // Hold the setup sign-in off the session while the restore runs, without
                // writing that account into the database. A failure before the schema is
                // replaced puts it back so the same page can upload another file.
                $setupProvider = $isChurchInfoMove ? AuthenticationManager::setAsideSessionProvider() : null;
                if ($isChurchInfoMove && !$setupProvider instanceof LocalAuthentication) {
                    throw new \RuntimeException(gettext('Log in to ChurchCRM as an administrator'), 403);
                }
                $wipeSession = static function (): void {
                    $_SESSION = [];
                    if (session_status() === PHP_SESSION_ACTIVE) {
                        session_regenerate_id(true);
                    }
                };
                try {
                    $job->execute();
                } catch (\Throwable $e) {
                    if ($setupProvider instanceof LocalAuthentication && !$job->databaseWasReplaced()) {
                        AuthenticationManager::restoreSessionProvider($setupProvider);
                    } elseif ($isChurchInfoMove && $job->databaseWasReplaced()) {
                        $wipeSession();
                        $signInAgain = true;
                    }
                    throw $e;
                }
                if ($isChurchInfoMove) {
                    // The setup account must never carry over to the restored database.
                    $wipeSession();
                    $_SESSION[InstallSetupService::CHURCHINFO_MOVE_SESSION_KEY] = true;
                }

                return $job;
            });

            return SlimUtils::renderJSON(
                $response,
                json_decode(
                    json_encode(
                        $RestoreJob,
                        JSON_THROW_ON_ERROR
                    ),
                    (bool) JSON_OBJECT_AS_ARRAY,
                    512,
                    JSON_THROW_ON_ERROR
                )
            );
        } catch (\Throwable $e) {
            $logger = LoggerUtils::getAppLogger();
            $logger->error('Restore failed', ['error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);

            $status = $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 500;

            // RestoreJob throws an actionable, translated message; fall back to a
            // generic one for anything thrown before it gets that far.
            $message = $e->getMessage() ?: gettext('Database restore failed');
            $extra = $signInAgain
                ? ['signIn' => SystemURLs::getRootPath() . '/session/begin']
                : [];
            return SlimUtils::renderErrorJSON($response, $message, $extra, $status, $e, $request);
        }
    };
    $group->post('/restore', $restore)->add(new BackupRestoreRoleAuthMiddleware());
    $group->post('/restore/churchinfo', $restore)
        ->add(function (Request $request, RequestHandlerInterface $handler): Response {
            return $handler->handle($request->withAttribute('churchInfoMove', true));
        })
        ->add(new CSRFMiddleware())
        ->add(new BackupRestoreRoleAuthMiddleware());

    $group->post('/download/{filename}', function (Request $request, Response $response, array $args): Response {
        $filename = $args['filename'];
        try {
            BackupDownloader::downloadBackup($filename);
            return $response;
        } catch (\Throwable $e) {
            $status = $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 500;
            return SlimUtils::renderErrorJSON($response, gettext('Download failed'), [], $status, $e, $request);
        }
    })->add(new CSRFMiddleware())->add(new BackupRestoreRoleAuthMiddleware());

    $group->delete('/reset', function (Request $request, Response $response): Response {
        $connection = Propel::getConnection();
        $logger = LoggerUtils::getAppLogger();

        $currentUser = AuthenticationManager::getCurrentUser();
        // Whoever resets becomes the Owner of the new database.
        if (!(new OwnerService())->mayChoose($currentUser)) {
            return SlimUtils::renderErrorJSON($response, gettext('Only the Owner can reset the database.'), [], 403, null, $request);
        }

        $logger->info('Database reset started');

        try {
            $droppedCount = SchemaRebuildLock::run(function () use ($connection, $logger, $currentUser): int {
                $person = $currentUser->getPerson();
                if (!SetupOwner::store([
                    'firstName'    => $person->getFirstName(),
                    'lastName'     => $person->getLastName(),
                    'email'        => $person->getEmail(),
                    'userName'     => $currentUser->getUserName(),
                    'passwordHash' => $currentUser->getPassword(),
                ])) {
                    throw new \RuntimeException('Include/SetupOwner.php could not be written; nothing was erased.');
                }
                // Disable foreign key checks to avoid constraint violations during drop
                $connection->exec('SET FOREIGN_KEY_CHECKS = 0;');

                // Get all tables and views
                $statement = $connection->prepare('SHOW FULL TABLES;');
                $statement->execute();
                $dbObjects = $statement->fetchAll();

                $droppedCount = 0;
                foreach ($dbObjects as $dbObject) {
                    $objectName = $dbObject[0];
                    $objectType = $dbObject[1];

                    try {
                        if ($objectType === 'VIEW') {
                            $dropSQL ="DROP VIEW `$objectName`;";
                        } else {
                            $dropSQL ="DROP TABLE `$objectName`;";
                        }

                        $connection->exec($dropSQL);
                        $droppedCount++;
                        $logger->debug("Dropped $objectType: $objectName");
                    } catch (\PDOException $e) {
                        $logger->warning('Failed to drop a database object', ['type' => $objectType, 'name' => $objectName, 'exception' => $e]);
                    }
                }

                // Re-enable foreign key checks
                $connection->exec('SET FOREIGN_KEY_CHECKS = 1;');

                $logger->info("Database reset completed - dropped $droppedCount objects (tables and views)");

                PhotoStorageService::deleteAll();

                TelemetryService::captureStartFresh();

                return $droppedCount;
            });

            // Destroy the session and clear the session cookie
            // This ensures the client doesn't send stale session cookies on subsequent requests
            $sessionName = session_name();
            $cookieParams = session_get_cookie_params();
            session_destroy();

            // Build Set-Cookie header to expire the session cookie
            $expiredCookie = sprintf(
                '%s=; expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0; path=%s%s%s',
                $sessionName,
                $cookieParams['path'] ?: '/',
                $cookieParams['domain'] ? '; domain=' . $cookieParams['domain'] : '',
                $cookieParams['secure'] ? '; secure' : ''
            );

            return SlimUtils::renderJSON(
                $response->withHeader('Set-Cookie', $expiredCookie),
                [
                    'success' => true,
                    'msg' => gettext('The database has been cleared.'),
                    'dropped' => $droppedCount,
                    'signInUserName' => $currentUser->getUserName(),
                ]
            );
        } catch (\Throwable $e) {
            return SlimUtils::renderErrorJSON($response, gettext('Database reset failed'), [], 500, $e, $request);
        }
    });

});

function exportChMeetings(Request $request, Response $response, array $args): Response
{
    $header_data = [
        'First Name',
        'Last Name',
        'Middle Name',
        'Gender',
        'Marital Status',
        'Anniversary',
        'Engagement Date',
        'Birthdate',
        'Mobile Phone',
        'Home Phone',
        'Email',
        'Facebook',
        'School',
        'Grade',
        'Employer',
        'Job Title',
        'Talents And Hobbies',
        'Address Line',
        'Address Line 2',
        'City',
        'State',
        'Zip Code',
        'Notes',
        'Join Date',
        'Family Id',
        'Family Role',
        'Baptism Date',
        'Baptism Location',
        'Nickname',
    ];
    // Eager-load families to avoid N+1 queries (getFamily() is called for every person)
    $people = PersonQuery::create()
        ->leftJoinWithFamily()
        ->find();
    $list = [];
    foreach ($people as $person) {
        $family = $person->getFamily();
        $anniversary = ($family ? $family->getWeddingdate(SystemConfig::getValue('sDateFormatLong')) : '');
        $familyRole = $person->getFamilyRoleName();
        if ($familyRole === 'Head of Household') {
            $familyRole = 'Primary';
        }

        $chPerson = [
            $person->getFirstName(),
            $person->getLastName(),
            $person->getMiddleName(),
            $person->getGenderName(),
            '',
            $anniversary,
            '',
            $person->getFormattedBirthDate(false),
            $person->getCellPhone(),
            $person->getHomePhone(),
            $person->getEmail(),
            $person->getFacebook(),
            '',
            $person->getGradeName() ?? '',
            '',
            '',
            '',
            $person->getAddress1(),
            $person->getAddress2(),
            $person->getCity(),
            $person->getState(),
            $person->getZip(),
            '',
            $person->getMembershipDate(SystemConfig::getValue('sDateFormatLong')),
            $family ? $family->getId() : '',
            $familyRole,
            '',
            '',
            ''
        ];
        $list[] = $chPerson;
    }

    // Use CsvExporter for RFC 4180 compliance and formula injection prevention
    CsvExporter::create(
        $header_data,
        $list,
        'ChMeetings',
        'UTF-8',
        true
    );

    return $response;
}
