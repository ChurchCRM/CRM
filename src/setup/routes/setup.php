<?php

use ChurchCRM\Service\AppIntegrityService;
use ChurchCRM\Service\DatabaseVersionService;
use ChurchCRM\Service\LocaleService;
use ChurchCRM\Service\TelemetryService;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\EmailAddress;
use ChurchCRM\Utils\SetupOwner;
use ChurchCRM\Utils\SystemIdentity;
use ChurchCRM\Utils\VersionUtils;
use ChurchCRM\Utils\URLValidator;
use ChurchCRM\Slim\SlimUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Slim\Routing\RouteCollectorProxy;
use Slim\Views\PhpRenderer;

$app->group('/', function (RouteCollectorProxy $group): void {
    $renderHandler = function (Request $request, Response $response): Response {
        $renderer = new PhpRenderer('templates/');
        $renderPage = 'setup-steps.php';
        $errorRoot = ($GLOBALS['CHURCHCRM_SETUP_ROOT_PATH'] ?? '') . '/errors';

        try {
            if (version_compare(phpversion(), VersionUtils::getRequiredPhpVersion(), '<')) {
                return $response->withHeader('Location', $errorRoot . '/php-error.php')->withStatus(302);
            }
        } catch (\RuntimeException) {
            return $response->withHeader('Location', $errorRoot . '/config-error.php')->withStatus(302);
        }

        // Use GLOBALS instead of SystemURLs (Config.php doesn't exist during setup)
        $view = ['sRootPath' => $GLOBALS['CHURCHCRM_SETUP_ROOT_PATH'] ?? ''];
        if ($renderPage === 'setup-steps.php') {
            $formValues = (array) $request->getParsedBody();
            unset($formValues['DB_PASSWORD'], $formValues['OWNER_PASSWORD'], $formValues['OWNER_PASSWORD_CONFIRM']);
            $view['formValues'] = $formValues;
            $view['locales'] = setup_locale_catalog();
            $requestedLocale = $formValues['LOCALE'] ?? $request->getQueryParams()['locale'] ?? null;
            $view['selectedLocale'] = is_supported_setup_locale($requestedLocale)
                ? $requestedLocale
                : (LocaleService::preferredLocale($request->getHeaderLine('Accept-Language'), $view['locales'])
                    ?? LocaleService::DEFAULT_LOCALE);
            $view['renderedLocale'] = activate_setup_locale($view['selectedLocale']);
            $view['setupToken'] = CSRFUtils::generateToken();
            TelemetryService::captureSetupStarted($view['renderedLocale']);
        }

        $response = $response->withAddedHeader('Vary', 'Accept-Language');
        if ($request->getMethod() === 'POST') {
            $response = $response->withHeader('Cache-Control', 'no-store');
        }

        return $renderer->render($response, $renderPage, $view);
    };

    $group->get('', $renderHandler);
    $group->get('/', $renderHandler);
    $group->post('Language', $renderHandler);

    $activateCheckLocale = function (Request $request, RequestHandler $handler): Response {
        $locale = $request->getQueryParams()['locale'] ?? null;
        $useRequested = is_string($locale) && $locale !== LocaleService::DEFAULT_LOCALE && is_supported_setup_locale($locale);
        activate_setup_locale($useRequested ? $locale : LocaleService::DEFAULT_LOCALE);

        return $handler->handle($request);
    };

    $group->get('SystemIntegrityCheck', function (Request $request, Response $response, array $args): Response {
        $integrityStatus = AppIntegrityService::verifyApplicationIntegrity();

        return SlimUtils::renderJSON($response, $integrityStatus);
    })->add($activateCheckLocale);

    $group->get('SystemPrerequisiteCheck', function (Request $request, Response $response, array $args): Response {
        $required = AppIntegrityService::getApplicationPrerequisites();

        return SlimUtils::renderJSON($response, $required);
    })->add($activateCheckLocale);

    $group->get('SystemFilesystemCheck', function (Request $request, Response $response, array $args): Response {
        $filesystem = AppIntegrityService::getFilesystemPrerequisites();

        return SlimUtils::renderJSON($response, $filesystem);
    })->add($activateCheckLocale);

    $group->get('SystemLocaleCheck', function (Request $request, Response $response, array $args): Response {
        $localeInfo = LocaleService::getLocaleSetupInfo(setup_locale_catalog());

        return SlimUtils::renderJSON($response, $localeInfo);
    })->add($activateCheckLocale);

    $postHandler = function (Request $request, Response $response, array $args): Response {
        // Use GLOBALS instead of SystemURLs (Config.php doesn't exist during setup)
        $docRoot = $GLOBALS['CHURCHCRM_SETUP_DOC_ROOT'] ?? dirname(__DIR__, 2);
        $configFile = $docRoot . '/Include/Config.php';
        if (file_exists($configFile)) {
            return SlimUtils::renderJSON($response, ['success' => false, 'reason' => 'setup_already_complete'], 403);
        }

        $setupData = (array) $request->getParsedBody();
        if (!CSRFUtils::verifyRequest($setupData)) {
            return SlimUtils::renderJSON($response, [
                'valid'   => false,
                'correct' => false,
                'reason'  => 'setup_token_invalid',
                'message' => gettext('Security token missing. Please refresh the page.'),
            ], 403);
        }
        $locale = $setupData['LOCALE'] ?? LocaleService::DEFAULT_LOCALE;
        try {
            $catalog = LocaleService::getSupportedLocales();
        } catch (\RuntimeException $e) {
            activate_setup_locale(LocaleService::DEFAULT_LOCALE);

            return SlimUtils::renderJSON($response, [
                'valid'   => true,
                'correct' => false,
                'reason'  => 'locale_catalog_unavailable',
                'message' => gettext('Files may be modified or missing. Consider re-deploying from an official release.'),
            ]);
        }
        $localeIsSupported = in_array($locale, array_column($catalog, 'locale'), true);
        activate_setup_locale($localeIsSupported ? $locale : LocaleService::DEFAULT_LOCALE);

        $messages = setup_field_messages();
        $checks = [
            'DB_SERVER_NAME' => [fn ($v): bool => (bool) is_valid_hostname($v), $messages['DB_SERVER_NAME']],
            'DB_SERVER_PORT' => [fn ($v): bool => (bool) is_valid_port($v), $messages['DB_SERVER_PORT']],
            'DB_NAME'        => [fn ($v): bool => (bool) is_valid_db_name($v), $messages['DB_NAME']],
            'DB_USER'        => [fn ($v): bool => (bool) is_valid_db_user($v), $messages['DB_USER']],
            'DB_PASSWORD'    => [fn ($v): bool => is_valid_db_password($v), $messages['DB_PASSWORD']],
            'URL'            => [fn ($v): bool => URLValidator::isValidConfigURL($v), $messages['URL']],
            'ROOT_PATH'      => [fn ($v): bool => (bool) is_valid_root_path($v), $messages['ROOT_PATH']],
            'OWNER_FIRST_NAME' => [fn ($v): bool => is_valid_person_name($v), $messages['OWNER_FIRST_NAME']],
            'OWNER_LAST_NAME'  => [fn ($v): bool => is_valid_person_name($v), $messages['OWNER_LAST_NAME']],
            'OWNER_EMAIL'      => [fn ($v): bool => mb_strlen(mb_trim($v)) <= 100 && EmailAddress::isValid($v), $messages['OWNER_EMAIL']],
            'OWNER_USERNAME'   => [fn ($v): bool => is_valid_owner_username($v), $messages['OWNER_USERNAME']],
            'OWNER_PASSWORD'   => [fn ($v): bool => is_valid_owner_password($v, $setupData), $messages['OWNER_PASSWORD']],
            'OWNER_PASSWORD_CONFIRM' => [fn ($v): bool => $v === ($setupData['OWNER_PASSWORD'] ?? null), $messages['OWNER_PASSWORD_CONFIRM']],
        ];
        $checks['LOCALE'] = [fn (): bool => $localeIsSupported, gettext('Select a language.')];
        $setupData['LOCALE'] = $locale;

        $errors = [];
        foreach ($checks as $field => [$isValid, $message]) {
            $value = $setupData[$field] ?? null;
            if (!is_string($value) || !$isValid($value)) {
                $errors[$field] = $message;
            }
        }
        if (!empty($errors)) {
            TelemetryService::captureInstallFailure('config_invalid');

            return SlimUtils::renderJSON($response, ['errors' => $errors], 400);
        }

        // Use sanitized values
        $dbServerName = sanitize_db_field($setupData['DB_SERVER_NAME']);
        $dbServerPort = preg_replace('/[^0-9]/', '', $setupData['DB_SERVER_PORT']);
        $dbName      = sanitize_db_field($setupData['DB_NAME']);
        $dbUser      = sanitize_db_field($setupData['DB_USER']);
        $dbPassword  = $setupData['DB_PASSWORD'];
        $rootPath    = $setupData['ROOT_PATH'];
        $url         = $setupData['URL'];

        // Prove these exact values before Config.php exists. A failure here leaves setup unlocked.
        $connection = connect_to_database($dbServerName, $dbServerPort, $dbName, $dbUser, $dbPassword);
        if ($connection['reason'] !== null) {
            TelemetryService::captureInstallFailure($connection['reason'], null, $connection['code']);

            return SlimUtils::renderJSON($response, [
                'valid'   => true,
                'correct' => false,
                'reason'  => $connection['reason'],
                'message' => $connection['message'],
            ]);
        }

        $databaseBlock = DatabaseVersionService::getBlockMessage($connection['version']);
        if ($databaseBlock !== null) {
            TelemetryService::captureInstallFailure('database_below_minimum', $connection['version']);

            return SlimUtils::renderJSON($response, [
                'valid'   => true,
                'correct' => false,
                'reason'  => 'database_below_minimum',
                'message' => $databaseBlock,
            ]);
        }

        $databaseWarning = DatabaseVersionService::getSecurityRiskMessage($connection['version']);

        // Held until the request ends, so a racing install cannot swap the first account under this Config.php.
        $setupLock = fopen($docRoot . '/Include/Config.php.example', 'r');
        flock($setupLock, LOCK_EX);
        if (file_exists($configFile)) {
            return SlimUtils::renderJSON($response, ['success' => false, 'reason' => 'setup_already_complete'], 403);
        }

        // An empty database gets its first account from the wizard; a database that already
        // holds an install keeps its own accounts. Saved before Config.php, so a failure leaves setup open.
        if (!$connection['databaseEmpty']) {
            SetupOwner::clear();
        } elseif (!SetupOwner::store(
            mb_trim($setupData['OWNER_FIRST_NAME']),
            mb_trim($setupData['OWNER_LAST_NAME']),
            mb_trim($setupData['OWNER_EMAIL']),
            $setupData['OWNER_USERNAME'],
            $setupData['OWNER_PASSWORD']
        )) {
            TelemetryService::captureInstallFailure('config_not_writable', $connection['version']);

            return SlimUtils::renderJSON($response, [
                'valid'   => true,
                'correct' => false,
                'reason'  => 'config_not_writable',
                'message' => gettext('ChurchCRM could not save Include/Config.php. Ask your web host to make the Include folder writable.'),
            ]);
        }

        $template = file_get_contents($docRoot . '/Include/Config.php.example');
        $template = strtr($template, [
            '||DB_SERVER_NAME||'   => escape_php_single_quoted($dbServerName),
            '||DB_SERVER_PORT||'   => escape_php_single_quoted($dbServerPort),
            '||DB_NAME||'          => escape_php_single_quoted($dbName),
            '||DB_USER||'          => escape_php_single_quoted($dbUser),
            '||DB_PASSWORD||'      => escape_php_single_quoted($dbPassword),
            '||ROOT_PATH||'        => escape_php_single_quoted($rootPath),
            '||URL||'              => escape_php_single_quoted($url),
            '// ||WIZARD_INSTALL||' => '$installedByWizard = true;',
            '// ||SETUP_LOCALE||'   => '$setupLocale = \''
                . escape_php_single_quoted($locale) . '\';',
        ]);

        // Mode 'x' creates the file only if it does not exist, so a second install request racing this one cannot overwrite it.
        $handle = @fopen($configFile, 'x');
        if ($handle === false && file_exists($configFile)) {
            return SlimUtils::renderJSON($response, ['success' => false, 'reason' => 'setup_already_complete'], 403);
        }
        $written = $handle !== false && fwrite($handle, $template) === strlen($template);
        if ($handle !== false) {
            fclose($handle);
        }
        if (!$written) {
            if ($handle !== false) {
                unlink($configFile);
            }
            SetupOwner::clear();
            TelemetryService::captureInstallFailure('config_not_writable', $connection['version']);

            return SlimUtils::renderJSON($response, [
                'valid'   => true,
                'correct' => false,
                'reason'  => 'config_not_writable',
                'message' => gettext('ChurchCRM could not save Include/Config.php. Ask your web host to make the Include folder writable.'),
            ]);
        }

        // Setup completing against a database that already holds an identity adopts it, the way
        // restore does. The identity file minted during the first setup attempts must not replace
        // the install's own ID when bootstrap next mirrors the file into sSystemID.
        if ($connection['systemId'] !== null) {
            SystemIdentity::adopt($connection['systemId']);
        }

        // Generate correct RewriteBase in all routing .htaccess files
        // now that $sRootPath is known. See #10563.
        $htaccessFailures = [];
        try {
            $htaccessFailures = \ChurchCRM\Utils\HtaccessGenerator::generateAll($rootPath, $docRoot);
        } catch (\Throwable $e) {
            error_log('HtaccessGenerator failed during setup: ' . $e->getMessage());
            $htaccessFailures = ['.htaccess'];
        }

        $failedChecks = $setupData['FAILED_SYSTEM_CHECKS'] ?? null;
        if (is_array($failedChecks) && $failedChecks !== []) {
            try {
                TelemetryService::captureSetupChecksBypassed($failedChecks);
            } catch (\Throwable) {
                // Setup can finish even if telemetry is unavailable.
            }
        }

        $result = [
            'valid'           => true,
            'correct'         => true,
            'databaseWarning' => $databaseWarning,
            'isFreshInstall'  => $connection['databaseEmpty'],
            'ownerUserName'   => $connection['databaseEmpty'] ? $setupData['OWNER_USERNAME'] : null,
        ];
        if ($htaccessFailures !== []) {
            $result['htaccessFailures'] = $htaccessFailures;
            $result['htaccessWarning'] = gettext('ChurchCRM could not set RewriteBase in the .htaccess files below, so pages will return 404 errors. Ask your web host to make them writable, or add RewriteBase with your install path to each file.');
        }

        return SlimUtils::renderJSON($response, $result);
    };

    $group->post('', $postHandler);
    $group->post('/', $postHandler);
});

function is_supported_setup_locale(mixed $locale): bool
{
    return in_array($locale, array_column(setup_locale_catalog(), 'locale'), true);
}

/** English only when locales.json is missing or unreadable, so the wizard and its checks still run. */
function setup_locale_catalog(): array
{
    static $catalog = null;
    if ($catalog === null) {
        try {
            $catalog = LocaleService::getSupportedLocales();
        } catch (\RuntimeException $e) {
            $catalog = [
                'English' => ['localeCode' => 'en-US', 'locale' => LocaleService::DEFAULT_LOCALE, 'languageCode' => 'en', 'countryCode' => 'US', 'nativeName' => 'English', 'isRTL' => false],
            ];
        }
    }

    return $catalog;
}

function activate_setup_locale(string $locale): string
{
    if (!function_exists('bindtextdomain') || !defined('LC_MESSAGES')) {
        return LocaleService::DEFAULT_LOCALE;
    }

    $messagesLocale = setlocale(LC_MESSAGES, $locale . '.UTF-8', $locale . '.utf8', $locale);
    if ($messagesLocale === false) {
        setlocale(LC_MESSAGES, 'C');
        $messagesLocale = 'C';
        $locale = LocaleService::DEFAULT_LOCALE;
    }

    // Gettext on some hosts reads the environment before the locale set by PHP.
    putenv('LC_ALL');
    putenv('LC_MESSAGES=' . $messagesLocale);
    putenv('LANGUAGE=' . $locale);
    bindtextdomain('messages', dirname(__DIR__, 2) . '/locale/textdomain');
    bind_textdomain_codeset('messages', 'UTF-8');
    textdomain('messages');

    return $locale;
}

// Config.php.example puts every value in a single-quoted PHP string; strtr() also stops a value containing another placeholder from being re-substituted
function escape_php_single_quoted($value)
{
    return addcslashes($value, "'\\");
}

// PDO::ATTR_TIMEOUT only limits opening the socket. A server that accepts it and never
// finishes the handshake is cut off by the read timeout.
function connect_to_database(string $host, string $port, string $name, string $user, string $password): array
{
    $previousReadTimeout = ini_set('mysqlnd.net_read_timeout', '5');

    try {
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%s;dbname=%s', $host, $port, $name),
            $user,
            $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
        );

        $hasTables = $pdo->query('SHOW TABLES')->fetchColumn() !== false;

        // A database that already belongs to an install carries that install's identity. A fresh
        // database has no config table yet, so a failed read simply means there is nothing to adopt.
        $storedSystemId = null;
        try {
            $value = $pdo->query("SELECT cfg_value FROM config_cfg WHERE cfg_name = 'sSystemID'")->fetchColumn();
            $storedSystemId = is_string($value) && $value !== '' ? $value : null;
        } catch (\Throwable) {
            $storedSystemId = null;
        }

        return [
            'version'       => (string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION),
            'systemId'      => $storedSystemId,
            'databaseEmpty' => !$hasTables,
            'reason'        => null,
            'message'       => null,
        ];
    } catch (\Throwable $e) {
        $code = TelemetryService::databaseErrorCode($e);
        $reason = TelemetryService::databaseFailureReason($code);

        return ['version' => null, 'reason' => $reason, 'message' => DatabaseVersionService::connectionMessage($reason), 'code' => $code];
    } finally {
        if ($previousReadTimeout !== false) {
            ini_set('mysqlnd.net_read_timeout', $previousReadTimeout);
        }
    }
}

// One plain sentence per field the installer has to fix. The wizard shows the same
// sentence when the browser finds the problem before sending the form.
function setup_field_messages(): array
{
    return [
        'DB_SERVER_NAME' => gettext('Enter the database host, like localhost or mysql.example.com. Use only letters, numbers, dots and dashes.'),
        'DB_SERVER_PORT' => gettext('Enter the database port as a number. It is usually 3306.'),
        'DB_NAME'        => gettext('Enter the database name. Use only letters, numbers, underscores, dashes and dots.'),
        'DB_USER'        => gettext('Enter the database user. Use only letters, numbers, underscores, dashes, dots and @.'),
        'DB_PASSWORD'    => gettext('Enter the password for the database user.'),
        'URL'            => gettext('Enter the web address, starting with http:// or https://.') . ' ' . gettext('It must end with /.'),
        'ROOT_PATH'      => gettext('Enter the folder starting with /, like /churchcrm, or leave it empty.'),
        'OWNER_FIRST_NAME' => gettext('First name is required'),
        'OWNER_LAST_NAME'  => gettext('Last name is required'),
        'OWNER_EMAIL'      => EmailAddress::validationMessage(),
        'OWNER_USERNAME'   => gettext('Enter a username of 3 to 50 characters with no spaces.'),
        'OWNER_PASSWORD'   => gettext('Use at least 8 characters. Do not use your name, your username or a common password.'),
        'OWNER_PASSWORD_CONFIRM' => gettext('Passwords do not match'),
    ];
}

// Fits per_FirstName / per_LastName (50 characters).
function is_valid_person_name(string $value): bool
{
    $name = mb_trim($value);

    return $name !== '' && mb_strlen($name) <= 50;
}

// Fits usr_UserName; a space would make the sign-in name ambiguous to type.
function is_valid_owner_username(string $value): bool
{
    return preg_match('/^\S{3,50}$/u', $value) === 1;
}

// The sign-in rules of a new install (iMinPasswordLength, aDisallowedPasswords) plus the
// retired seeded default; SystemConfig is not readable before the database exists.
function is_valid_owner_password(string $value, array $setupData): bool
{
    $obvious = ['changeme', 'password', 'christian'];
    foreach (['OWNER_FIRST_NAME', 'OWNER_LAST_NAME', 'OWNER_USERNAME', 'OWNER_EMAIL'] as $field) {
        if (is_string($setupData[$field] ?? null)) {
            $obvious[] = mb_strtolower(mb_trim($setupData[$field]));
        }
    }

    // User::isPasswordValid() never accepts a blank password.
    return mb_trim($value) !== '' && strlen($value) >= 8 && !in_array(mb_strtolower($value), $obvious, true);
}

function sanitize_db_field($value)
{
    // Allow only letters, numbers, underscore, dash, dot, colon, and @
    return preg_replace('/[^a-zA-Z0-9_\-\.:\@]/', '', $value);
}

// Hostname: letters, numbers, dash, dot, no @ or :
function is_valid_hostname($value)
{
    // Hostnames: RFC 1123, allow a-z, 0-9, dash, dot, no @ or :
    return preg_match('/^(?=.{1,253}$)([a-zA-Z0-9\-]{1,63}\.)*[a-zA-Z0-9\-]{1,63}$/', $value);
}

// DB name: letters, numbers, underscore, dash, dot
function is_valid_db_name($value)
{
    return preg_match('/^[a-zA-Z0-9_\-\.]+$/', $value);
}

// DB user: allow @ (for Azure), letters, numbers, underscore, dash, dot
function is_valid_db_user($value)
{
    return preg_match('/^[a-zA-Z0-9_\-\.@]+$/', $value);
}

// DB password: allow anything except empty string
function is_valid_db_password($value)
{
    return strlen($value) > 0;
}
function is_valid_port($value)
{
    return preg_match('/^[0-9]{1,5}$/', $value) && (int)$value > 0 && (int)$value < 65536;
}

function is_valid_root_path($value)
{
    // Allow empty string OR a path starting with / (no trailing slash)
    return preg_match('#^(|\/[a-zA-Z0-9_\-\.\/]*)$#', $value);
}
