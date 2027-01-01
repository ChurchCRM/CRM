<?php

namespace ChurchCRM;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Authentication\Exceptions\PasswordChangeException;
use ChurchCRM\Backup\LiveSchemaSetAside;
use ChurchCRM\dto\LocaleInfo;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\model\ChurchCRM\Version;
use ChurchCRM\Portal\MemberLanguage;
use ChurchCRM\Service\DatabaseBelowMinimumException;
use ChurchCRM\Service\DatabaseVersionService;
use ChurchCRM\Service\InstallSetupService;
use ChurchCRM\Service\SystemService;
use ChurchCRM\Service\LocaleService;
use ChurchCRM\Service\PhotoStorageService;
use ChurchCRM\Service\TelemetryService;
use ChurchCRM\Utils\SQLImportException;
use Ramsey\Uuid\Uuid;
use ChurchCRM\Service\UpgradeService;
use ChurchCRM\Service\UserService;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\RedirectUtils;
use ChurchCRM\Utils\RequestUtils;
use ChurchCRM\Utils\SchemaRebuildLock;
use ChurchCRM\Utils\SetupOwner;
use ChurchCRM\Utils\SQLUtils;
use ChurchCRM\Utils\SystemIdentity;
use ChurchCRM\Utils\VersionUtils;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Connection\Exception\ConnectionException;
use Propel\Runtime\Connection\ConnectionWrapper;
use Propel\Runtime\Connection\DebugPDO;
use Propel\Runtime\Propel;
use Propel\Runtime\ServiceContainer\ServiceContainerInterface;

class Bootstrapper
{
    // Constants for magic values
    private const int DEFAULT_MYSQL_PORT = 3306;
    private const string LOCALE_DOMAIN = 'messages';
    private const string SESSION_PREFIX = 'CRM-';
    private const string DEFAULT_CHARSET = 'utf8mb4';
    private const int PROPEL_CONFIG_VERSION = 2; // Perpl ORM configuration version
    private const string LOCALHOST_IDENTIFIER = 'localhost';
    private const int REBUILD_RETRY_SECONDS = 5;
    private const string SEEDED_ADMIN_PASSWORD = 'changeme';

    private const int INSTALL_STALLED_SECONDS = 60;

    private const string INSTALL_WAIT_COOKIE = 'churchcrm_install_wait';
    private const int DATABASE_RETRY_SECONDS = 30;
    
    private static ?ConnectionManagerSingle $manager = null;
    private static ?string $dbClassName = null;
    private static ?string $databaseServerName = null;
    private static ?int $databasePort = null;
    private static ?string $databaseUser = null;
    private static ?string $databasePassword = null;
    private static ?string $databaseName = null;
    private static ?string $rootPath = null;
    private static ?bool $lockURL = null;
    private static ?array $allowableURLs = null;

    private static ?Logger $bootStrapLogger = null;
    private static bool $restoreUndone = false;
    private static ?ServiceContainerInterface $serviceContainer = null;
    private static bool $initialized = false;

    /**
     * Initialize the ChurchCRM system
     * 
     * @param string $sSERVERNAME Database server hostname
     * @param string|int|null $dbPort Database server port (defaults to 3306)
     * @param string $sUSER Database username
     * @param string $sPASSWORD Database password
     * @param string $sDATABASE Database name
     * @param string $sRootPath Application root path
     * @param bool $bLockURL Whether to enforce URL restrictions
     * @param array $URL Array of allowed URLs
     * @param bool $installedByWizard Whether the setup wizard created Config.php
     * @param ?string $setupLocale Locale chosen in the setup wizard
     * 
     * @throws \InvalidArgumentException If required parameters are empty
     */
    public static function init(string $sSERVERNAME, $dbPort, string $sUSER, string $sPASSWORD, string $sDATABASE, string $sRootPath, bool $bLockURL, array $URL, bool $installedByWizard = false, ?string $setupLocale = null): void
    {
        // Prevent double initialization
        if (self::$initialized) {
            return;
        }
        
        global $debugBootstrapper;
        
        // Set default timezone before any logging to ensure consistent log file naming
        date_default_timezone_set('UTC');
        // Validate required parameters
        self::validateInitParameters($sSERVERNAME, $sUSER, $sPASSWORD, $sDATABASE, $sRootPath);
        
        self::$databaseServerName = $sSERVERNAME;
        self::$databaseUser = $sUSER;
        self::$databasePassword = $sPASSWORD;
        self::$databasePort = self::normalizePort($dbPort);
        self::$databaseName = $sDATABASE;
        self::$rootPath = $sRootPath;
        self::$lockURL = $bLockURL;
        self::$allowableURLs = $URL;

        try {
            SystemURLs::init($sRootPath, $URL, dirname(__DIR__));
            // Report where the application thinks its document root and log file
            // are. Only emitted when $debugBootstrapper is enabled in Config.php:
            // the application logger is not configured yet at this point (and the
            // whole purpose of the line is to find out where that log would go),
            // so this diagnostic has to use error_log().
            if (!empty($debugBootstrapper)) {
                $docRoot = SystemURLs::getDocumentRoot();
                $logPath = LoggerUtils::buildLogFilePath('debug');
                error_log("[Bootstrap Debug] DocumentRoot: $docRoot, LogPath: $logPath");
            }
        } catch (\Exception $e) {
            self::handleBootstrapFailure($e, 'SystemURLs initialization failed');
        }
        if ($debugBootstrapper) {
            self::$bootStrapLogger = LoggerUtils::getAppLogger(Level::Debug->value);
        } else {
            self::$bootStrapLogger = LoggerUtils::getAppLogger(Level::Info->value);
        }

        self::$bootStrapLogger->debug("Starting ChurchCRM");
        SystemURLs::checkAllowedURL($bLockURL, $URL);
        self::initPropel();

        // Checked before the session starts: the request doing the rebuild may hold this visitor's session.
        $isDatabaseEmpty = self::isDatabaseEmpty();
        if (SchemaRebuildLock::isHeld()) {
            self::gettingReady();
        }
        if ($isDatabaseEmpty && !$installedByWizard && self::operatorAdminPassword() === null && SetupOwner::read() === null) {
            self::adminPasswordRequired();
        }
        $schemaInstalled = false;
        try {
            $schemaInstalled = $isDatabaseEmpty
                && self::installIntoEmptyDatabase($installedByWizard ? $setupLocale : null);
        } catch (DatabaseBelowMinimumException $e) {
            self::stopForUnsupportedDatabase($e->getMessage());

            return;
        }
        self::initSession();

        // A rebuild can start after the check above and take the tables away.
        try {
            self::initFromDatabase($installedByWizard, $schemaInstalled);
        } catch (\Throwable $e) {
            self::gettingReadyIfRebuilding();
            throw $e;
        }
    }

    /**
     * The waiting page reloads itself, so a short-lived cookie remembers when this browser
     * started waiting. After a minute the message also says what to ask the host to check.
     */
    private static function installationWaitMessage(): string
    {
        $now = time();
        $since = (int) ($_COOKIE[self::INSTALL_WAIT_COOKIE] ?? 0);
        if ($since <= 0 || $since > $now) {
            $since = $now;
        }
        // Each reload renews the cookie. It expires soon after the page stops reloading.
        setcookie(self::INSTALL_WAIT_COOKIE, (string) $since, [
            'expires' => $now + 120,
            'path' => SystemURLs::getRootPath() . '/',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        $message = InputUtils::escapeHTML(gettext('This takes a moment. This page will continue on its own.'));
        if ($now - $since >= self::INSTALL_STALLED_SECONDS) {
            $message .= '<p class="mt-2 mb-0">' . InputUtils::escapeHTML(gettext('Still waiting? Ask your host to check the ChurchCRM log and the database permissions.')) . '</p>';
        }

        return $message;
    }

    private static function initFromDatabase(bool $installedByWizard, bool $schemaInstalled): void
    {
        // Initialize SystemConfig with database values only once during bootstrap
        // Fallback error handlers (connectionFailure, systemFailure) will call init() without parameters.
        // Rows of retired keys stay until the database is current, so the upgrade
        // scripts below can still read them.
        if (!SystemConfig::isInitialized()) {
            SystemConfig::init(ConfigQuery::create()->find(), self::isDBCurrent());
        }

        self::configureLogging();
        self::configureLocale();
        if (!self::isDBCurrent()) {
            $dbVersion = VersionUtils::getDBVersion();
            $softwareVersion = VersionUtils::getInstalledVersion();

            if ($dbVersion === '') {
                self::gettingReadyIfRebuilding();
                // Tables without a version row and nobody rebuilding: an install that never finished.
                self::systemFailure(
                    self::installationWaitMessage(),
                    gettext('Installation in progress'),
                    refreshSeconds: self::REBUILD_RETRY_SECONDS
                );
            }

            if (version_compare($softwareVersion, $dbVersion, '>')) {
                // Software is newer than DB — auto-upgrade the database
                if (session_status() !== PHP_SESSION_ACTIVE) {
                    @session_start();
                }
                if (!empty($_SESSION['dbUpgradeError'])) {
                    // Keep a failed upgrade on the error page until an administrator repairs it.
                    $upgradePath = SystemURLs::getRootPath() . '/external/system/db-upgrade';
                    if (parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) !== $upgradePath) {
                        RedirectUtils::redirect('external/system/db-upgrade');
                    }
                    self::$initialized = true;
                    return;
                } else {
                    try {
                        self::$bootStrapLogger->info("Auto-upgrading database from $dbVersion to $softwareVersion");
                        if (!UpgradeService::upgradeDatabaseVersion(true)) {
                            $_SESSION['dbUpgradePending'] = true;
                            $upgradePath = SystemURLs::getRootPath() . '/external/system/db-upgrade';
                            if (parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) !== $upgradePath) {
                                RedirectUtils::redirect('external/system/db-upgrade');
                            }
                            // Keep requests away from application tables until the schema is current.
                            self::$initialized = true;
                            return;
                        }
                        self::$bootStrapLogger->info('Database auto-upgrade completed successfully');
                    } catch (DatabaseBelowMinimumException $e) {
                        self::putBackRestoreThatCannotUpgrade();
                        self::stopForUnsupportedDatabase($e->getMessage());

                        return;
                    } catch (\Throwable $e) {
                        if ($e->getCode() === 409) {
                            $_SESSION['dbUpgradePending'] = true;
                            $upgradePath = SystemURLs::getRootPath() . '/external/system/db-upgrade';
                            if (parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) !== $upgradePath) {
                                RedirectUtils::redirect('external/system/db-upgrade');
                            }
                            self::$initialized = true;
                            return;
                        }
                        // Issue 2 fix: log the full exception detail but store only a generic
                        // message in session — the error page is unauthenticated, so we must
                        // not expose SQL, table names, or filesystem paths.
                        // UpgradeService already reported this failure to telemetry.
                        self::$bootStrapLogger->error('Database auto-upgrade failed', ['exception' => $e, 'telemetry' => false]);
                        self::putBackRestoreThatCannotUpgrade();
                        $_SESSION['dbUpgradeError'] = gettext('An automatic database upgrade was attempted but failed. Please check the server logs or contact your system administrator.');
                        RedirectUtils::redirect('external/system/db-upgrade');
                    }
                }
            } else {
                // DB version is newer than software — user must upgrade the software
                $requestUri = $_SERVER['REQUEST_URI'] ?? $_SERVER['SCRIPT_NAME'] ?? '';
                $isOnUpgradePage = str_contains($requestUri, '/external/system');

                if (!$isOnUpgradePage) {
                    self::$bootStrapLogger->warning('Database is newer than software; redirecting to version mismatch page', ['dbVersion' => $dbVersion, 'softwareVersion' => $softwareVersion]);
                    RedirectUtils::redirect('external/system/db-upgrade');
                }
            }
        }

        if (self::$restoreUndone) {
            self::markRestoreUndone();
        }
        if (!empty($_SESSION['dbRestoreUndone']) && RedirectUtils::isPageNavigation()
            && parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) !== SystemURLs::getRootPath() . '/external/system/db-upgrade') {
            RedirectUtils::redirect('external/system/db-upgrade');
        }

        // The system ID file is canonical: sSystemID mirrors it, and a lost file is rewritten from sSystemID.
        // Runs AFTER the DB-upgrade check above: writing to config_cfg before the
        // schema is current fatals when a restored/older database's config_cfg is
        // missing a column default the current Propel model expects on INSERT.
        $storedSystemId = (string) SystemConfig::getValue('sSystemID');
        $systemId = SystemIdentity::ensure($storedSystemId !== '' ? $storedSystemId : Uuid::uuid4()->toString());
        if ($systemId !== null && $systemId !== $storedSystemId) {
            SystemConfig::setValue('sSystemID', $systemId);
        }

        // One-time install provenance: a channel that cannot write config itself
        // (Docker, a hosting panel) names itself via CHURCHCRM_INSTALL_SOURCE.
        TelemetryService::stampInstallSourceFromEnvironment();

        if ($installedByWizard) {
            TelemetryService::stampWizardInstallSource();
        }

        TelemetryService::captureHeartbeat();

        if ($schemaInstalled) {
            TelemetryService::captureSetupCompleted($installedByWizard);
        }

        LoggerUtils::resetAppLoggerLevel();

        // Mark as initialized
        self::$initialized = true;
    }
    
    /**
     * Validates required initialization parameters
     * Note: rootPath can be empty string for top-level installations, so we don't validate it
     */
    private static function validateInitParameters(string $serverName, string $user, string $password, string $database, string $rootPath): void
    {
        if (empty($serverName)) {
            throw new \InvalidArgumentException('Database server name cannot be empty');
        }
        if (empty($user)) {
            throw new \InvalidArgumentException('Database user cannot be empty');
        }
        if (empty($password)) {
            throw new \InvalidArgumentException('Database password cannot be empty');
        }
        if (empty($database)) {
            throw new \InvalidArgumentException('Database name cannot be empty');
        }
        // rootPath validation: empty string is valid for top-level installations
        // Only check for obviously invalid values
        if (trim($rootPath) !== $rootPath) {
            throw new \InvalidArgumentException('Root path cannot have leading or trailing whitespace');
        }
    }
    
    /**
     * Handles bootstrap failures with proper logging and error display
     */
    private static function handleBootstrapFailure(\Exception $e, string $context = 'Bootstrap failure'): void
    {
        // Log the error if logger is available
        if (self::$bootStrapLogger) {
            self::$bootStrapLogger->error('Bootstrap failure', [
                'exception' => $e,
                'context' => $context
            ]);
        }
        
        require_once __DIR__ . '/../errors/template.php';
        standaloneActivateLocale();
        self::systemFailure(gettext('ChurchCRM could not start. The ChurchCRM log has the details.'), gettext('ChurchCRM could not start'));
    }
    
    /**
     * Normalize port number from mixed types to integer
     * 
     * @param string|int|null $port Port number in various formats
     * @return int Normalized port number
     */
    private static function normalizePort($port): int
    {
        if ($port === null || $port === '') {
            return self::DEFAULT_MYSQL_PORT;
        }
        
        if (is_string($port)) {
            $port = trim($port);
            if ($port === '') {
                return self::DEFAULT_MYSQL_PORT;
            }
            $port = (int)$port;
        }
        
        if (!is_int($port) || $port <= 0 || $port > 65535) {
            return self::DEFAULT_MYSQL_PORT;
        }
        
        return $port;
    }
    
    /**
     * Check if the bootstrapper has been initialized
     * 
     * @return bool True if initialized, false otherwise
     */
    public static function isInitialized(): bool
    {
        return self::$initialized;
    }
    
    /**
     * Get the current bootstrap logger
     * 
     * @return Logger|null The logger instance or null if not initialized
     */
    public static function getLogger(): ?Logger
    {
        return self::$bootStrapLogger;
    }
    /**
     * The request's language: a member session's own (MemberLanguage), else the
     * staff account's `ui.locale` setting, else the church's `sLanguage`.
     */
    public static function getCurrentLocale(): LocaleInfo
    {
        $memberLocale = MemberLanguage::forSession();
        if ($memberLocale !== null) {
            return new LocaleInfo(SystemConfig::getValue('sLanguage'), $memberLocale);
        }

        $userLocale = "";
        try {
            $userLocale =  AuthenticationManager::getCurrentUser()->getSetting("ui.locale");
        } catch (\Exception) {
            //maybe user is logged in
        }
        return new LocaleInfo(SystemConfig::getValue('sLanguage'), $userLocale);
    }

    /**
     * Runs `$work` with gettext in `$locale`, then puts the request's locale
     * back. For text meant for someone other than the person making the
     * request, such as an email to a member in their own language. Catalog
     * selection follows LocaleInfo, including its fallback for missing OS locales.
     */
    public static function inLocale(string $locale, callable $work): mixed
    {
        $previous = setlocale(LC_ALL, '0');
        $previousLanguage = getenv('LANGUAGE');
        if ((new LocaleInfo($locale, null))->activate() === false) {
            LoggerUtils::getAppLogger()->warning('Failed to set locale for text in another language; using the catalog fallback', ['locale' => $locale]);
        }
        setlocale(LC_NUMERIC, 'C');
        try {
            return $work();
        } finally {
            putenv($previousLanguage === false ? 'LANGUAGE' : 'LANGUAGE=' . $previousLanguage);
            if ($previous !== false) {
                setlocale(LC_ALL, $previous);
            }
        }
    }

    /** The church's locale, validated against the shipped catalog like LocaleInfo validates it. */
    public static function churchLocale(): string
    {
        return (new LocaleInfo((string) SystemConfig::getValue('sLanguage'), null))->getSystemLocale();
    }

    /** Builds text that belongs to the church, such as a PDF or an office email, in its language. */
    public static function inChurchLocale(callable $work): mixed
    {
        return self::inLocale(self::churchLocale(), $work);
    }

    /**
     * Configure locale settings with proper error handling
     */
    private static function configureLocale(): void
    {
        global $aLocaleInfo, $localeInfo;
        
        try {
            // Configure timezone
            $timezone = SystemConfig::getValue('sTimeZone');
            if ($timezone) {
                self::$bootStrapLogger->debug("Setting TimeZone to: " . $timezone);
                date_default_timezone_set($timezone);
            }

            // Get locale information
            $localeInfo = self::getCurrentLocale();
            self::$bootStrapLogger->debug("Setting locale to: " . $localeInfo->getLocale());
            
            $localeInfo->activate();

            // Get numeric and monetary locale settings
            $aLocaleInfo = LocaleInfo::normalizeLocaleStrings(localeconv());

            // This is needed to avoid some bugs in various libraries like fpdf
            // http://www.velanhotels.com/fpdf/FAQ.htm#6
            setlocale(LC_NUMERIC, 'C');

            // Configure text domain
            $domain = self::LOCALE_DOMAIN;
            $sLocaleDir = SystemURLs::getDocumentRoot() . '/locale/textdomain';
            self::$bootStrapLogger->debug("Setting local text domain bind to: " . $sLocaleDir);
            
            if (!is_dir($sLocaleDir)) {
                self::$bootStrapLogger->warning('Locale directory does not exist', ['directory' => $sLocaleDir]);
            }
            
            bind_textdomain_codeset($domain, 'UTF-8');
            bindtextdomain($domain, $sLocaleDir);
            textdomain($domain);
            self::$bootStrapLogger->debug("Locale configuration complete");
            
        } catch (\Exception $e) {
            self::$bootStrapLogger->error('Locale configuration failed', ['exception' => $e]);
            // Continue with default locale settings
        }
    }

    /**
     * Logs a failed database connection and shows the error page.
     */
    private static function connectionFailure(string $error, int $errorCode): never
    {
        $error = $error === '' ? 'none captured' : $error;
        $portDisplay = (self::$databaseServerName === self::LOCALHOST_IDENTIFIER) ? "Unix socket" : (string)self::$databasePort;
        // Need to initialise otherwise logging etc will fail!
        if (!SystemConfig::isInitialized()) {
            SystemConfig::init();
        }
        LoggerUtils::getAppLogger()->error('Database connection failed', ['host' => self::$databaseServerName, 'port' => $portDisplay, 'user' => self::$databaseUser, 'error' => $error]);
        $reason = TelemetryService::databaseFailureReason($errorCode);
        require_once __DIR__ . '/../errors/template.php';
        standaloneActivateLocale();
        // A configured install passed the setup connection test, so an unreachable server is most often a host outage.
        $unreachable = $reason === 'database_host_unreachable';
        $message = $unreachable
            ? gettext('The database server is not answering.') . ' ' . gettext('If ChurchCRM was working before, the server is most likely restarting, and this page tries again on its own.') . ' ' . gettext('If this keeps happening, ask your web host to check the database server.')
            : DatabaseVersionService::connectionMessage($reason);
        self::systemFailure(InputUtils::escapeHTML($message), gettext('Database Connection Failed'), $reason, $errorCode, $unreachable ? self::DATABASE_RETRY_SECONDS : 0);
        exit;
    }
    private static function initPropel(): void
    {
        self::$bootStrapLogger->debug("Initializing Propel ORM");
        // ==== ORM
        self::$dbClassName = '\\' . ConnectionWrapper::class;
        self::$serviceContainer = Propel::getServiceContainer();
        self::$serviceContainer->checkVersion(self::PROPEL_CONFIG_VERSION);
        self::$serviceContainer->setAdapterClass('default', 'mysql');
        self::$manager = new ConnectionManagerSingle('default');
        self::$manager->setConfiguration(self::buildConnectionManagerConfig());
        self::$serviceContainer->setConnectionManager(self::$manager);
        self::$serviceContainer->setDefaultDatasource('default');
        require_once __DIR__ . '/Config/PropelDatabaseMap.php';
        self::$bootStrapLogger->debug("Initialized Propel ORM");
    }
    private static function isDatabaseEmpty(): bool
    {
        self::$bootStrapLogger->debug("Checking for ChurchCRM Database tables");
        try {
            $connection = Propel::getConnection();
            $query = "SHOW TABLES FROM `" . self::$databaseName . "`";
            $statement = $connection->prepare($query);
            $statement->execute();
            $results = $statement->fetchAll(\PDO::FETCH_COLUMN);
            if (LiveSchemaSetAside::restoreRecorded($results)) {
                try {
                    $ready = LiveSchemaSetAside::recoverAbandoned(self::$restoreUndone);
                } catch (\Throwable $e) {
                    self::$bootStrapLogger->error('Could not finish an interrupted restore', ['exception' => $e]);
                    $ready = false;
                }
                if (!$ready) {
                    self::systemFailure(
                        InputUtils::escapeHTML(gettext('A database restore is running or could not be finished yet. This page tries again in a few seconds.')),
                        gettext('Database restore in progress'),
                        refreshSeconds: self::REBUILD_RETRY_SECONDS
                    );
                }
                $statement->execute();
                $results = $statement->fetchAll(\PDO::FETCH_COLUMN);
            }
            if (count($results) === 0) {
                self::$bootStrapLogger->debug("No database tables found");
                return true;
            }
            self::$bootStrapLogger->debug("Found " . count($results) . " Database tables");
            return false;
        } catch (ConnectionException $e) {
            $cause = $e;
            while ($cause->getPrevious() !== null) {
                $cause = $cause->getPrevious();
            }
            self::connectionFailure($cause->getMessage(), TelemetryService::databaseErrorCode($e));
        } catch (\PDOException $e) {
            self::$bootStrapLogger->error('Database check failed', ['exception' => $e]);
            require_once __DIR__ . '/../errors/template.php';
            standaloneActivateLocale();
            self::systemFailure(InputUtils::escapeHTML(gettext('ChurchCRM could not read the database. Check the database name and user permissions with your web host.')), gettext('Database Access Failed'), 'database_access_failed');
            return true; // This line won't be reached due to systemFailure() calling exit()
        }
    }
    /** True when this request installed the schema. */
    private static function installIntoEmptyDatabase(?string $setupLocale): bool
    {
        $blockMessage = DatabaseVersionService::getBlockMessage();
        if ($blockMessage !== null) {
            throw new DatabaseBelowMinimumException($blockMessage);
        }
        if (!SchemaRebuildLock::acquire()) {
            self::gettingReady();
        }
        try {
            // Another request may have finished the install since the first look.
            if (!self::isDatabaseEmpty()) {
                return false;
            }
            self::installChurchCRMSchema($setupLocale);

            return true;
        } catch (\Throwable $e) {
            TelemetryService::captureInstallFailure($e instanceof SQLImportException ? 'schema_import_failed' : 'other');
            throw $e;
        } finally {
            SchemaRebuildLock::release();
        }
    }

    private static function gettingReadyIfRebuilding(): void
    {
        try {
            $rebuilding = SchemaRebuildLock::isHeld();
        } catch (\Throwable $lockError) {
            try {
                self::$bootStrapLogger?->warning('Could not check schema rebuild lock', ['exception' => $lockError]);
            } catch (\Throwable $logError) {
                error_log('Could not check schema rebuild lock: ' . $lockError->getMessage() . ' (log failed: ' . $logError->getMessage() . ')');
            }

            return;
        }

        if ($rebuilding) {
            self::gettingReady();
        }
    }

    /**
     * A restored backup whose upgrade failed gives way to the database it replaced, which
     * already runs on this version. Returns only when no restore was waiting on the upgrade.
     */
    private static function putBackRestoreThatCannotUpgrade(): void
    {
        try {
            if (!LiveSchemaSetAside::putBackFailedUpgrade()) {
                return;
            }
        } catch (\Throwable $e) {
            self::$bootStrapLogger->error('Could not put the previous database back after the upgrade failed', ['exception' => $e]);

            return;
        }
        self::markRestoreUndone();
        RedirectUtils::redirect('external/system/db-upgrade');
    }

    private static function markRestoreUndone(): void
    {
        unset($_SESSION['dbUpgradePending'], $_SESSION['dbUpgradeError'], $_SESSION['dbUpgradeBlocked'], $_SESSION[InstallSetupService::CHURCHINFO_MOVE_SESSION_KEY]);
        $_SESSION['dbRestoreUndone'] = true;
    }

    /**
     * The server is below the minimum. Nothing has been written to the database.
     * A request that is already on the notice page stays there; any other request is sent to it.
     */
    private static function stopForUnsupportedDatabase(string $message): void
    {
        self::reportUnsupportedDatabase($message);
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, $message . PHP_EOL);
            exit(1);
        }
        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }
        $_SESSION['dbUpgradeBlocked'] = $message;
        unset($_SESSION['dbUpgradePending'], $_SESSION['dbUpgradeError']);

        $upgradePath = SystemURLs::getRootPath() . '/external/system/db-upgrade';
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
        if ($path !== $upgradePath) {
            RedirectUtils::redirect('external/system/db-upgrade');
        }
        self::$initialized = true;
    }

    /** Once per blocked session. */
    private static function reportUnsupportedDatabase(string $message): void
    {
        if (PHP_SAPI !== 'cli') {
            if (session_status() !== PHP_SESSION_ACTIVE) {
                @session_start();
            }
            if (($_SESSION['dbUpgradeBlocked'] ?? null) === $message) {
                return;
            }
        }
        try {
            if (SystemConfig::isInitialized()) {
                // An existing church that cannot move to the new release.
                TelemetryService::captureUpgradeFailure(VersionUtils::getInstalledVersion(), 'database_below_minimum');
                TelemetryService::captureHeartbeat();
            } else {
                TelemetryService::captureInstallFailure('database_below_minimum', SystemService::getDBServerVersion());
            }
        } catch (\Throwable $e) {
            self::$bootStrapLogger->warning('Telemetry for the blocked database failed', ['exception' => $e]);
        }
    }

    /**
     * Tells a visitor who arrives mid-rebuild to wait; the page reloads the same address by itself.
     */
    private static function gettingReady(): never
    {
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, 'ChurchCRM is rebuilding its database. Try again shortly.' . PHP_EOL);
            exit(75);
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code(503);
        header('Retry-After: ' . self::REBUILD_RETRY_SECONDS);
        header('Cache-Control: no-store');
        require_once __DIR__ . '/../errors/template.php';
        if (!isset($GLOBALS['localeInfo'])) {
            standaloneActivateLocale();
        }
        renderGettingReadyPage(SystemURLs::getRootPath(), self::REBUILD_RETRY_SECONDS);
        exit();
    }
    private static function installChurchCRMSchema(?string $setupLocale): void
    {
        self::$bootStrapLogger->info("Installing ChurchCRM Schema");
        $connection = Propel::getConnection();
        $version = new Version();
        $version->setVersion(VersionUtils::getInstalledVersion());
        $version->setUpdateStart(new \DateTime());
        SQLUtils::sqlImport(SystemURLs::getDocumentRoot() . '/mysql/install/Install.sql', $connection);
        $connection->transaction(function () use ($setupLocale, $version, $connection): void {
            // A hosted install is reachable before its owner signs in; the operator's password replaces the seeded default.
            $adminPassword = self::operatorAdminPassword();
            if ($adminPassword !== null) {
                $admin = UserQuery::create()->findPk(1, $connection);
                $admin->updatePassword($adminPassword);
                if (self::isInstallPasswordStrong($admin, $adminPassword)) {
                    $admin->setNeedPasswordChange(false);
                } else {
                    // The operator's password is set, but it is too weak to be the final one:
                    // the first sign-in still has to replace it (#12832).
                    self::$bootStrapLogger->warning('CHURCHCRM_ADMIN_PASSWORD is too weak to clear the forced password change; the Admin must choose a new password at first sign-in');
                }
                $admin->save($connection);
            }
            $owner = SetupOwner::read();
            if ($owner !== null) {
                self::nameFirstAccount($owner, $connection);
            }
            if ($setupLocale !== null && in_array($setupLocale, array_column(LocaleService::getSupportedLocales(), 'locale'), true)) {
                SystemConfig::init(ConfigQuery::create()->find($connection), true);
                SystemConfig::setValue('sLanguage', $setupLocale);
                SystemConfig::setValue('sSetupLocale', $setupLocale, true);
                // The first sign-in otherwise takes the browser's language over the one just chosen.
                UserService::saveLocale(1, $setupLocale);
            }

            $version->setUpdateEnd(new \DateTime());
            $version->save($connection);
        });
        // Record numbers start again at 1, so a leftover 1.jpg would show on the new person 1.
        PhotoStorageService::deleteAll();
        SetupOwner::clear();
        self::$bootStrapLogger->info("Installed ChurchCRM Schema version: " . VersionUtils::getInstalledVersion());
    }
    /**
     * The first Admin password the operator set in CHURCHCRM_ADMIN_PASSWORD, or null when
     * it is unset, blank, or the seeded default that every install's sign-in page names.
     */
    public static function operatorAdminPassword(): ?string
    {
        $password = getenv('CHURCHCRM_ADMIN_PASSWORD');
        if ($password === false || mb_trim($password) === '' || $password === self::SEEDED_ADMIN_PASSWORD) {
            return null;
        }

        return $password;
    }

    /**
     * An install the setup wizard did not start has nobody waiting to change the seeded
     * password, so the first visitor could claim the Admin account. The database stays empty.
     */
    private static function adminPasswordRequired(): never
    {
        $message = sprintf(
            gettext('ChurchCRM will not create the Admin account with the default password. Set %1$s to the first administrator password and restart ChurchCRM, or remove %2$s and run the setup wizard.'),
            'CHURCHCRM_ADMIN_PASSWORD',
            'Include/Config.php'
        );
        if (!SystemConfig::isInitialized()) {
            SystemConfig::init();
        }
        self::$bootStrapLogger->error('Install stopped: CHURCHCRM_ADMIN_PASSWORD is unset, blank, or the default password');
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, $message . PHP_EOL);
            exit(1);
        }
        self::systemFailure(InputUtils::escapeHTML($message), gettext('Administrator Password Required'));
        exit();
    }

    /**
     * The seeded first account becomes the person named in setup or by a database
     * reset. It is already the Owner. The password arrives as a hash.
     *
     * @param array<string, string> $owner
     */
    private static function nameFirstAccount(array $owner, ConnectionInterface $connection): void
    {
        $admin = UserQuery::create()->findPk(1, $connection);
        $admin->getPerson($connection)
            ->setFirstName($owner['firstName'])
            ->setLastName($owner['lastName'])
            ->setEmail($owner['email'])
            ->save($connection);
        $admin->setUserName($owner['userName'])
            ->setPassword($owner['passwordHash'])
            ->setNeedPasswordChange(false)
            ->save($connection);
    }
    /**
     * Only a strong operator password clears the Admin's forced first-sign-in change:
     * a value the normal password rules reject does not (#12832). The rules read
     * SystemConfig, so initialize it from the just-installed schema first, as the
     * locale setup in installChurchCRMSchema does.
     */
    private static function isInstallPasswordStrong(User $admin, string $adminPassword): bool
    {
        if (!SystemConfig::isInitialized()) {
            SystemConfig::init(ConfigQuery::create()->find());
        }
        try {
            $admin->validateNewPassword($adminPassword);

            return true;
        } catch (PasswordChangeException) {
            return false;
        }
    }
    /**
     * Initialize PHP session with secure settings
     */
    public static function initSession(): void
    {
        // Configure secure session cookie options before starting the session.
        // HttpOnly prevents client-side JavaScript from reading the cookie (mitigates XSS cookie theft).
        // SameSite=Lax blocks the cookie from being sent on cross-site POST requests (mitigates CSRF).
        // Secure flag is set when the connection is HTTPS — either directly via $_SERVER['HTTPS']
        // or behind a TLS-terminating reverse proxy listed in CHURCHCRM_TRUSTED_PROXIES that
        // sets X-Forwarded-Proto (see RequestUtils::isHttps()).
        $isHttps = RequestUtils::isHttps();

        // The cookie path is scoped to the application root so the cookie is sent for all
        // ChurchCRM routes. getRootPath() returns the admin-configured $sRootPath from Config.php
        // (e.g. '/churchcrm' for a subdirectory install, '' for a root install). Fall back to '/'
        // for root-level installs where getRootPath() returns an empty string.
        $cookiePath = SystemURLs::getRootPath() ?: '/';

        // A session id the server did not issue is refused, not adopted (session fixation).
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');

        session_set_cookie_params([
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => $isHttps,
            'path'     => $cookiePath,
        ]);

        // Keep the seven-day minimum before SystemConfig loads and honor longer PHP settings.
        $configuredLifetime = ini_parse_quantity((string) ini_get('session.gc_maxlifetime'));
        ini_set('session.gc_maxlifetime', (string) max(604800, $configuredLifetime));

        // Initialize the session
        $sessionName = self::SESSION_PREFIX . hash("md5", SystemURLs::getDocumentRoot());
        session_cache_limiter('private_no_expire:');
        session_name($sessionName);
        session_start();
        self::$bootStrapLogger->debug("Session initialized: " . $sessionName);
        
        // Always refresh the installed version in the session so it stays current after upgrades
        $_SESSION['sSoftwareInstalledVersion'] = VersionUtils::getInstalledVersion();
    }
    private static function configureLogging(): void
    {
        // PHP Logs
        $phpLogPath = LoggerUtils::buildLogFilePath("php");
        self::$bootStrapLogger->debug("Configuring PHP logs at :" . $phpLogPath);
        ini_set('log_errors', 1);
        ini_set('error_log', $phpLogPath);

        // ORM Logs - only enabled when BOTH debug mode is on AND log level is DEBUG.
        // Root cause: Propel's ConnectionWrapper::log() hardcodes $logger->info()
        // for every SQL query - the level is not configurable from outside.
        // Fix: a processor remaps every INFO record to DEBUG before it hits the handler,
        // so ORM queries are correctly classified as DEBUG-level entries.
        if (SystemConfig::debugEnabled() && LoggerUtils::isDebugLogLevel()) {
            $ormLogPath = LoggerUtils::buildLogFilePath("orm");
            $ormLogger = new Logger('ormLogger');
            self::$bootStrapLogger->debug("Configuring ORM logs at :" . $ormLogPath);
            self::$dbClassName = '\\' . DebugPDO::class;
            self::$manager->setConfiguration(self::buildConnectionManagerConfig());

            // Remap INFO → DEBUG: Propel hardcodes ->info() for all SQL queries.
            // Without this, every SQL entry appears as INFO regardless of log level config.
            $ormLogger->pushProcessor(function (LogRecord $record): LogRecord {
                if ($record->level === Level::Info) {
                    return new LogRecord(
                        datetime: $record->datetime,
                        channel: $record->channel,
                        level: Level::Debug,
                        message: $record->message,
                        context: $record->context,
                        extra: $record->extra,
                    );
                }
                return $record;
            });

            $ormHandler = new StreamHandler($ormLogPath, Level::Debug->value);
            $ormHandler->setFormatter(LoggerUtils::createFormatter());
            $ormLogger->pushHandler($ormHandler);
            self::$serviceContainer->setLogger('defaultLogger', $ormLogger);
        }
    }

    /**
     * Generate database DSN string
     * 
     * @return string Database connection string
     */
    public static function getDSN(): string
    {
        return 'mysql:host=' . self::$databaseServerName . ';port=' . self::$databasePort . ';dbname=' . self::$databaseName;
    }

    private static function buildConnectionManagerConfig(): array
    {
        self::$databasePort ??= self::DEFAULT_MYSQL_PORT;
        return [
            'dsn' => Bootstrapper::getDSN(),
            'user' => self::$databaseUser,
            'password' => self::$databasePassword,
            'settings' => [
                'charset' => self::DEFAULT_CHARSET,
                'queries' => ["SET sql_mode=(SELECT REPLACE(REPLACE(@@sql_mode,'ONLY_FULL_GROUP_BY',''),'NO_ZERO_DATE',''))"],
            ],
            'classname' => self::$dbClassName,
            'model_paths' => [
                0 => 'src',
                1 => 'vendor',
            ],
        ];
    }

    /**
     * Blocking failure page on the shared standalone error layout.
     *
     * @param string      $message      HTML built by the caller, with every dynamic value already escaped
     * @param string|null $reportReason fixed reason code for standaloneReportInstallFailure(); never the message
     * @param int|null    $reportErrorCode MySQL error number for a database failure
     * @param int         $refreshSeconds reload the page after this many seconds and answer 503; 0 answers 500
     */
    public static function systemFailure(string $message, string $header = '', ?string $reportReason = null, ?int $reportErrorCode = null, int $refreshSeconds = 0): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        if ($refreshSeconds > 0) {
            http_response_code(503);
            header('Retry-After: ' . $refreshSeconds);
        } else {
            http_response_code(500);
        }

        try {
            require_once __DIR__ . '/../errors/template.php';
            if ($reportReason !== null) {
                standaloneReportInstallFailure($reportReason, $reportErrorCode);
            }
            try {
                $rootPath = SystemURLs::getRootPath();
            } catch (\Throwable) {
                $rootPath = standaloneRootPath();
            }
            if (str_starts_with($reportReason ?? '', 'database_')) {
                $message .= '<br/><a href="' . SystemURLs::attributed('https://docs.churchcrm.io/installation/database-setup-troubleshooting', 'database_error_help') . '" target="_blank" rel="noopener noreferrer">' . gettext('How to fix database connection problems') . '</a>';
            }
            $title = $header !== '' ? $header : gettext('Setup failure');
            $content = '<div class="alert alert-danger mb-0" role="alert">' . $message . '</div>';
            // Added after buildGitHubIssueBody(), which replaces every URL in the body.
            $issueBody = buildGitHubIssueBody($header, '### ' . $header . "\n\nThe message is left out because it can name this server and database.")
                . "\n### Log\n\nThe ChurchCRM log records the specific reason. Paste the matching lines here, with names removed: " . standaloneLoggingDocsUrl() . "\n";
            renderErrorPage($rootPath, $title, '❌', 'danger', $content, $issueBody, $refreshSeconds);
        } catch (\Throwable) {
            echo self::systemFailureFallbackHtml($message, $refreshSeconds);
        }
        exit();
    }
    
        private static function systemFailureFallbackHtml(string $message, int $refreshSeconds): string
        {
        $refreshTag = $refreshSeconds > 0 ? '<meta http-equiv="refresh" content="' . $refreshSeconds . '">' : '';

        return '<!DOCTYPE html><html><head><meta charset="utf-8">' . $refreshTag . '<title>' . gettext('ChurchCRM Error') . '</title></head><body><h1>' . gettext('ChurchCRM Error') . '</h1><p>' . $message . '</p></body></html>';
        }

    public static function isDBCurrent(): bool
    {
        // Entry points call this after init() too, where a rebuild can still take version_ver away.
        try {
            $dbVersion = VersionUtils::getDBVersion();
        } catch (\Throwable $e) {
            self::gettingReadyIfRebuilding();
            throw $e;
        }
        $installVersion = VersionUtils::getInstalledVersion();
        self::$bootStrapLogger->debug("Checking versions: " . $dbVersion . " == " . $installVersion);
        return $dbVersion == $installVersion;
    }
}
