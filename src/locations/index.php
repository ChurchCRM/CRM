<?php

require_once __DIR__ . '/../Include/LoadConfigs.php';

use ChurchCRM\Slim\RouteCache;
use ChurchCRM\Slim\Middleware\Request\Auth\ManagePlacesRoleAuthMiddleware;
use ChurchCRM\Slim\MvcAppFactory;

$app = MvcAppFactory::create('/locations', [
    'dashboardUrl' => '/locations/',
    'dashboardText' => gettext('Back to Places'),
    'roleMiddleware' => ManagePlacesRoleAuthMiddleware::class,
]);

require __DIR__ . '/routes/locations.php';

RouteCache::configure($app);
$app->run();
