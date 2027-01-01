<?php

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Service\HealthCheckService;
use ChurchCRM\Slim\RouteCache;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Plugin\PluginManager;
use ChurchCRM\Slim\Middleware\AuthMiddleware;
use ChurchCRM\Slim\Middleware\CorsMiddleware;
use ChurchCRM\Slim\Middleware\LoginAsPersonMiddleware;
use ChurchCRM\Slim\Middleware\SecurityHeadersMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Volunteer\Middleware\VolunteerPortalMemberMiddleware;
use Slim\Factory\AppFactory;

// The health probe answers before the config loads: loading the config bootstraps the
// app, and the bootstrap upgrades an out-of-date database and starts a session.
$crmRequestPath = rtrim((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/');
if (str_ends_with($crmRequestPath, '/api/public/health') && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    define('CHURCHCRM_HEALTH_CHECK', true);
    require_once __DIR__ . '/../vendor/autoload.php';
    HealthCheckService::respond(__DIR__ . '/../Include/Config.php');

    return;
}

require_once __DIR__ . '/../Include/LoadConfigs.php';

// Get base path by combining $sRootPath from Config.php with /api endpoint
// Examples: '' + '/api' = '/api' (root install)
//           '/churchcrm' + '/api' = '/churchcrm/api' (subdirectory install)
$basePath = SlimUtils::getBasePath('/api');

$app = AppFactory::create();
$app->setBasePath($basePath);

$app->addBodyParsingMiddleware();
$app->addRoutingMiddleware();

// Error middleware must be added AFTER routing (Slim 4 LIFO: last added = first executed)
// displayErrorDetails driven by config: true in debug mode, false in production
$errorMiddleware = $app->addErrorMiddleware(SystemConfig::debugEnabled(), true, true);
SlimUtils::registerDefaultJsonErrorHandler($errorMiddleware);

$app->add(new CorsMiddleware());
$app->add(new VolunteerPortalMemberMiddleware());
$app->add(new LoginAsPersonMiddleware());
$app->add(AuthMiddleware::class);
$app->add(SecurityHeadersMiddleware::class);

// Initialize plugin system so hook-based plugins (e.g. HookManager::doAction(Hooks::CRON_RUN)
// from the background timer job endpoint) have their listeners registered
PluginManager::init(SystemURLs::getDocumentRoot() . '/plugins');

// Group routes for better organization
require __DIR__ . '/routes/calendar/events.php';
require __DIR__ . '/routes/calendar/calendar.php';
require __DIR__ . '/routes/locations.php';
require __DIR__ . '/routes/finance/finance-deposits.php';
require __DIR__ . '/routes/finance/finance-donation-funds.php';
require __DIR__ . '/routes/finance/finance-expenses.php';
require __DIR__ . '/routes/finance/finance-fiscalyear.php';
require __DIR__ . '/routes/finance/finance-fundraisers.php';
require __DIR__ . '/routes/finance/finance-payments.php';
require __DIR__ . '/routes/people/address-suggestions.php';
require __DIR__ . '/routes/people/people-family.php';
require __DIR__ . '/routes/people/people-families.php';
require __DIR__ . '/routes/people/people-groups.php';
require __DIR__ . '/routes/people/groups-properties.php';
require __DIR__ . '/routes/people/groups-form-props.php';
require __DIR__ . '/routes/people/people-person.php';
require __DIR__ . '/routes/people/people-persons.php';
require __DIR__ . '/routes/people/people-sign-in-email.php';
require __DIR__ . '/routes/people/people-properties.php';
require __DIR__ . '/routes/people/notes.php';
require __DIR__ . '/routes/people/why-came.php';
require __DIR__ . '/routes/people/people-important-dates.php';
require __DIR__ . '/routes/people/people-register.php';
require __DIR__ . '/routes/people/timeline.php';
require __DIR__ . '/routes/people/people-attendance.php';
require __DIR__ . '/routes/portal/portal-calendar.php';
require __DIR__ . '/routes/portal/portal-directory.php';
require __DIR__ . '/routes/portal/portal-emails.php';
require __DIR__ . '/routes/portal/portal-giving.php';
require __DIR__ . '/routes/portal/portal-me.php';
require __DIR__ . '/routes/portal/portal-plugins.php';
require __DIR__ . '/routes/public/public.php';
require __DIR__ . '/routes/public/public-data.php';
require __DIR__ . '/routes/public/public-calendar.php';
require __DIR__ . '/routes/public/public-portal-calendar.php';
require __DIR__ . '/routes/public/public-user.php';
require __DIR__ . '/routes/public/public-register.php';
require __DIR__ . '/routes/system/system-issues.php';
require __DIR__ . '/routes/system/community-feedback.php';
require __DIR__ . '/routes/system/header-badges.php';
require __DIR__ . '/routes/system/update-notice.php';
require __DIR__ . '/routes/system/report-presets.php';
require __DIR__ . '/routes/ministries/ministries-scopes.php';
require __DIR__ . '/routes/ministries/ministries-setup.php';
require __DIR__ . '/routes/ministries/ministries-schedule.php';
require __DIR__ . '/routes/ministries/ministries-events.php';
require __DIR__ . '/routes/ministries/ministries-assignment.php';
require __DIR__ . '/routes/ministries/ministries-me.php';
require __DIR__ . '/routes/ministries/ministries-dashboard.php';
require __DIR__ . '/routes/cart.php';
require __DIR__ . '/routes/email.php';
require __DIR__ . '/routes/email-log.php';
require __DIR__ . '/routes/background.php';
require __DIR__ . '/routes/geocoder.php';
require __DIR__ . '/routes/search.php';
require __DIR__ . '/routes/users/user.php';
require __DIR__ . '/routes/users/user-current.php';
require __DIR__ . '/routes/users/user-settings.php';
require __DIR__ . '/routes/map.php';

RouteCache::configure($app);
$app->run();
