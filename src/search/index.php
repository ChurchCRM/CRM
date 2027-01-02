<?php

require_once __DIR__ . '/../Include/LoadConfigs.php';

use ChurchCRM\Slim\MvcAppFactory;
use ChurchCRM\Slim\RouteCache;

$app = MvcAppFactory::create('/search');

require __DIR__ . '/routes/search.php';

RouteCache::configure($app);
$app->run();
