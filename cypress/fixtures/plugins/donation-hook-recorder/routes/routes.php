<?php

use ChurchCRM\Plugin\PluginManager;
use ChurchCRM\Slim\Middleware\Request\Auth\AdminRoleAuthMiddleware;
use ChurchCRM\Slim\SlimUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

$app->get('/donation-hook-recorder/calls', function (Request $request, Response $response): Response {
    return SlimUtils::renderJSON($response, PluginManager::getPlugin('donation-hook-recorder')->getCalls());
})->add(AdminRoleAuthMiddleware::class);
