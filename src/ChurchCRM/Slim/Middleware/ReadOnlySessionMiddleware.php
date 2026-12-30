<?php

namespace ChurchCRM\Slim\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Releases the session lock before a read-only route runs, so a page's concurrent
 * AJAX requests do not queue behind each other. $_SESSION stays readable; a route
 * that writes session state must not use this middleware.
 */
final class ReadOnlySessionMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        return $handler->handle($request);
    }
}
