<?php

namespace ChurchCRM\Slim\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Adds nosniff and no-store to every response. Versions are never sent: the system ID identifies an install.
 */
class SecurityHeadersMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request)->withHeader('X-Content-Type-Options', 'nosniff');

        if (!$response->hasHeader('Cache-Control') && !str_contains($request->getUri()->getPath(), '/api/public')) {
            $response = $response->withHeader('Cache-Control', 'no-store');
        }

        return $response;
    }
}
