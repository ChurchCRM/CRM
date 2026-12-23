<?php

require_once __DIR__ . '/../Include/LoadConfigs.php';

use ChurchCRM\Slim\RouteCache;
use ChurchCRM\Slim\MvcAppFactory;

// The signed-in staff user's own account.
$app = MvcAppFactory::create('/account');

require __DIR__ . '/routes/account.php';

RouteCache::configure($app);
$app->run();
