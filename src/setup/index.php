<?php

use ChurchCRM\Slim\RouteCache;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Slim\Middleware\VersionMiddleware;
use ChurchCRM\Slim\Middleware\CorsMiddleware;
use ChurchCRM\Utils\SystemIdentity;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Exception\HttpNotFoundException;
use Slim\Factory\AppFactory;
use Slim\Psr7\Response as SlimResponse;

// Detect base path from server variables - no Config.php dependency.
// Computed before the Config.php existence check so the redirect URL is correct.
// For /churchcrm/setup/index.php -> SCRIPT_NAME = /churchcrm/setup/index.php
// For /setup/index.php           -> SCRIPT_NAME = /setup/index.php
$scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '/setup/index.php');
$basePath = dirname($scriptName); // Gets /churchcrm/setup or /setup

// Calculate root path (parent of setup directory)
// /churchcrm/setup -> /churchcrm
// /setup -> ''
$rootPath = dirname($basePath);
if ($rootPath === '/' || $rootPath === '.') {
    $rootPath = '';
}

$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?? '';

// Fallback: SCRIPT_NAME sometimes lacks the subdir prefix on some server configs
if ($rootPath === '') {
    $trimmedPath = rtrim($requestPath, '/');
    if ($trimmedPath !== '') {
        $candidate = preg_replace('#/setup(?:/.*)?$#', '', $trimmedPath);
        if ($candidate !== null && $candidate !== $trimmedPath) {
            $candidate = rtrim($candidate, '/');
            if ($candidate !== '') {
                $rootPath = $candidate;
            }
        }
    }
}

if ($rootPath !== '' && $rootPath[0] !== '/') {
    $rootPath = '/' . $rootPath;
}

// Use __DIR__ so the check resolves against the script path, not the server CWD
// (CWD-relative paths fail under PHP-FPM where CWD is the document root).
if (file_exists(__DIR__ . '/../Include/Config.php')) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
        && in_array($requestPath, ["{$rootPath}/setup", "{$rootPath}/setup/"], true)
    ) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'reason' => 'setup_already_complete']);
        exit;
    }
    header("Location: {$rootPath}/");
    exit;
}

require_once __DIR__ . '/../vendor/autoload.php';

// The identity exists before any configuration or database, so every install attempt reports as one system.
SystemIdentity::ensure();

SystemURLs::init($rootPath, [], dirname(__DIR__));
$GLOBALS['CHURCHCRM_SETUP_ROOT_PATH'] = $rootPath;
$GLOBALS['CHURCHCRM_SETUP_DOC_ROOT'] = dirname(__DIR__);

// A missing PHP extension (gettext, PDO MySQL) would fatal inside the wizard; show the requirements page instead.
$requirementsRootPath = $rootPath;
require __DIR__ . '/../Include/CheckRequirements.php';

$app = AppFactory::create();
$app->setBasePath($basePath);

// Simple error handler for setup (no database/logging dependencies)
// Error middleware must be added AFTER routing (LIFO) so it wraps
// the routing layer and can catch HttpNotFoundException as a proper 404.
// Note: Setup runs before Config.php exists, so use lightweight error handler.
$app->addBodyParsingMiddleware();
$app->addRoutingMiddleware();
$errorMiddleware = $app->addErrorMiddleware(true, true, true);
$errorMiddleware->setDefaultErrorHandler(function (
    ServerRequestInterface $request,
    \Throwable $exception,
    bool $displayErrorDetails,
    bool $logErrors,
    bool $logErrorDetails
) {
    $response = new SlimResponse();
    
    // Determine HTTP status code
    $statusCode = 500;
    if ($exception instanceof HttpNotFoundException) {
        $statusCode = 404;
    } elseif ($exception instanceof HttpMethodNotAllowedException) {
        $statusCode = 405;
    }
    
    // Build error response with request details for debugging
    $errorData = [
        'error' => $exception->getMessage(),
        'code' => $exception->getCode(),
        'request' => [
            'method' => $request->getMethod(),
            'path' => $request->getUri()->getPath()
        ]
    ];
    
    // Never include file/line/trace in setup responses to avoid leaking internals
    
    $response->getBody()->write(json_encode($errorData, JSON_PRETTY_PRINT));
    return $response->withStatus($statusCode)->withHeader('Content-Type', 'application/json');
});

// CORS and version middleware

$app->add(VersionMiddleware::class);
$app->add(new CorsMiddleware());

require __DIR__ . '/routes/setup.php';

RouteCache::configure($app);
$app->run();
