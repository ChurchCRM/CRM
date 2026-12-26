<?php

require_once __DIR__ . '/../Include/LoadConfigs.php';

use ChurchCRM\Slim\RouteCache;
use ChurchCRM\Slim\MvcAppFactory;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\Middleware\Request\Auth\ManageFundraisersRoleAuthMiddleware;
use ChurchCRM\Slim\Middleware\Request\Setting\FundraiserEnabledMiddleware;
use Slim\Routing\RouteCollectorProxy;

// Global gate: every /fundraiser/* request requires login (AuthMiddleware) AND
// the ManageFundraisers permission (ManageFundraisersRoleAuthMiddleware).
// Fundraiser item/paddle deletion uses this role gate, not the unrelated
// DeleteRecords flag that protects person and family records.
$app = MvcAppFactory::create('/fundraiser', [
    'dashboardUrl'  => '/fundraiser/',
    'dashboardText' => gettext('Return to Fundraiser Dashboard'),
    'roleMiddleware' => ManageFundraisersRoleAuthMiddleware::class,
]);

// Register routes inside a group guarded by CSRFMiddleware and
// FundraiserEnabledMiddleware (LIFO: FundraiserEnabled runs first, then CSRF).
// The route files reference $app, so alias the group proxy to $app for them.
$app->group('', function (RouteCollectorProxy $group): void {
    $app = $group;
    require __DIR__ . '/routes/fundraiser.php';
    require __DIR__ . '/routes/paddle-num.php';
    require __DIR__ . '/routes/donated-item.php';
    require __DIR__ . '/routes/donors.php';
    require __DIR__ . '/routes/cart-to-fundraiser.php';
    require __DIR__ . '/routes/batch-winner.php';
    require __DIR__ . '/routes/reports.php';
    require __DIR__ . '/routes/statement.php';
})->add(new CSRFMiddleware())->add(new FundraiserEnabledMiddleware());

RouteCache::configure($app);
$app->run();
