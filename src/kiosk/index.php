<?php

require_once __DIR__ . '/../Include/LoadConfigs.php';

use ChurchCRM\Slim\RouteCache;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\KioskDevice;
use ChurchCRM\model\ChurchCRM\KioskDeviceQuery;
use ChurchCRM\Plugin\PluginManager;
use ChurchCRM\Slim\Middleware\AuthMiddleware;
use ChurchCRM\Slim\Middleware\CorsMiddleware;
use ChurchCRM\Slim\Middleware\SecurityHeadersMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\RequestUtils;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;
use Slim\Factory\AppFactory;


// Get base path by combining $sRootPath from Config.php with /kiosk endpoint
$basePath = SlimUtils::getBasePath('/kiosk');

// Determine if this is an admin route or a device route
$requestPath = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$isAdminRoute = str_starts_with($requestPath, $basePath . '/admin') || str_starts_with($requestPath, $basePath . '/api');

// For device routes, handle kiosk device initialization
if (!$isAdminRoute) {
    $registrationOpen = new \DateTimeImmutable(SystemConfig::getValue('sKioskVisibilityTimestamp')) > new \DateTimeImmutable()
        && KioskDeviceQuery::create()->filterByAccepted(false)->count() < KioskDevice::MAX_PENDING;

    if (is_string($_COOKIE['kioskCookie'] ?? null)) {
        $g = hash('sha256', $_COOKIE['kioskCookie']);
        $Kiosk = KioskDeviceQuery::create()
              ->findOneByGUIDHash($g);

        if ($Kiosk === null) {
            // Kiosk was deleted - only allow re-registration if window is open
            if ($registrationOpen) {
                $Kiosk = new KioskDevice();
                $Kiosk->setGUIDHash($g);
                $Kiosk->setAccepted(false);
                $Kiosk->save();
            } else {
                // Window closed - clear cookie and show registration disabled page
                setcookie('kioskCookie', '', [
                    'expires'  => time() - 3600,
                    'path'     => SystemURLs::getRootPath() . '/kiosk/',
                    'httponly'  => true,
                    'secure'   => RequestUtils::isHttps(),
                    'samesite' => 'Lax',
                ]);
                http_response_code(401);
                require __DIR__ . '/templates/registration-closed.php';
                exit;
            }
        }
    } elseif ($registrationOpen) {
        // No cookie and registration window is open - create new kiosk
        $guid = bin2hex(random_bytes(32));
        setcookie('kioskCookie', $guid, [
            'expires'  => time() + (90 * 24 * 60 * 60), // 90 days
            'path'     => SystemURLs::getRootPath() . '/kiosk/',
            'httponly'  => true,
            'secure'   => RequestUtils::isHttps(),
            'samesite' => 'Lax',
        ]);
        // Populate $_COOKIE for current request since setcookie() doesn't
        $_COOKIE['kioskCookie'] = $guid;
        $Kiosk = new KioskDevice();
        $Kiosk->setGUIDHash(hash('sha256', $guid));
        $Kiosk->setAccepted(false);
        $Kiosk->save();
    } else {
        // No cookie and registration window is closed - show registration disabled page
        http_response_code(401);
        require __DIR__ . '/templates/registration-closed.php';
        exit;
    }
}

// Helper function to retrieve kiosk device from cookie (instead of container)
// Captures the already-initialized $Kiosk to handle newly created devices in the current request
$getKioskFromCookie = function () use ($Kiosk): ?KioskDevice {
    return $Kiosk ?? null;
};

// Create app (no container needed - Slim 4 works fine without one)
$GLOBALS['app'] = $app = AppFactory::create();
$app->setBasePath($basePath);

$app->addBodyParsingMiddleware();
$app->addRoutingMiddleware();

// Error middleware must be added AFTER routing (Slim 4 LIFO: last added = first executed)
$errorMiddleware = $app->addErrorMiddleware(true, true, true);

// Custom error handler
$errorMiddleware->setDefaultErrorHandler(function (
    Request $request,
    Throwable $exception,
    bool $displayErrorDetails,
    bool $logErrors,
    bool $logErrorDetails
) use ($app) {
    $logger = LoggerUtils::getAppLogger();

    if ($exception instanceof HttpNotFoundException) {
        $logger->debug('Kiosk 404 redirect', ['path' => $request->getUri()->getPath()]);
        $response = $app->getResponseFactory()->createResponse(302);

        return $response->withHeader('Location', SystemURLs::getRootPath() . '/kiosk/admin');
    }

    // Log full error details server-side for debugging
    $logger->error('Kiosk error', [
        'exception' => $exception::class,
        'message'   => $exception->getMessage(),
        'file'      => $exception->getFile(),
        'line'      => $exception->getLine(),
    ]);

    // Return generic message to client
    $response = $app->getResponseFactory()->createResponse(500);

    return SlimUtils::renderJSON($response, [
        'success' => false,
        'error'   => gettext('An unexpected error occurred. Please contact your administrator.'),
    ]);
});

$app->add(new CorsMiddleware());
$app->add(SecurityHeadersMiddleware::class);

// Initialize plugin system so Notification::send() can access Vonage SMS and OpenLP plugins
PluginManager::init(SystemURLs::getDocumentRoot() . '/plugins');

// Device routes (no auth middleware - uses kiosk cookie)
// Pass helper function to device routes
$deviceGetKiosk = $getKioskFromCookie;
require __DIR__ . '/routes/device.php';

// Admin routes (requires admin auth)
require __DIR__ . '/routes/admin.php';
require __DIR__ . '/routes/api/kiosks.php';

// Run app
RouteCache::configure($app);
$app->run();
