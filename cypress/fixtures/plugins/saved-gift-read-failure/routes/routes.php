<?php

use ChurchCRM\Plugin\PluginManager;
use ChurchCRM\Slim\Middleware\Request\Auth\AdminRoleAuthMiddleware;
use ChurchCRM\Slim\SlimUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

$app->post('/saved-gift-read-failure/arm', function (Request $request, Response $response): Response {
    PluginManager::getPlugin('saved-gift-read-failure')->arm((((array) $request->getParsedBody())['logFails'] ?? false) === true);

    return SlimUtils::renderJSON($response, ['armed' => true]);
})->add(AdminRoleAuthMiddleware::class);
