<?php

require_once __DIR__ . '/../Include/LoadConfigs.php';

use ChurchCRM\Slim\RouteCache;
use ChurchCRM\Slim\MvcAppFactory;

$app = MvcAppFactory::create('/people', [
    'dashboardUrl' => '/people/dashboard',
    'dashboardText' => gettext('Back to People Dashboard'),
]);

// Register routes
require __DIR__ . '/routes/dashboard.php';
require __DIR__ . '/routes/people.php';
require __DIR__ . '/routes/family.php';
require __DIR__ . '/routes/family-editor.php';
require __DIR__ . '/routes/person.php';
require __DIR__ . '/routes/person-editor.php';
require __DIR__ . '/routes/view.php';
require __DIR__ . '/routes/cart.php';
require __DIR__ . '/routes/email.php';
require __DIR__ . '/routes/text.php';
require __DIR__ . '/routes/self-register.php';
require __DIR__ . '/routes/map.php';
require __DIR__ . '/routes/reports.php';
require __DIR__ . '/routes/labels.php';
require __DIR__ . '/routes/sign-in-email.php';
require __DIR__ . '/routes/properties.php';
require __DIR__ . '/routes/address-suggestions.php';
require __DIR__ . '/routes/important-dates.php';
require __DIR__ . '/routes/register.php';

RouteCache::configure($app);
$app->run();
