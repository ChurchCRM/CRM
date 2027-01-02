<?php

require_once __DIR__ . '/../Include/LoadConfigs.php';

use ChurchCRM\Slim\MvcAppFactory;
use ChurchCRM\Slim\RouteCache;

$app = MvcAppFactory::create('/system');

require __DIR__ . '/routes/system.php';

RouteCache::configure($app);
$app->run();
