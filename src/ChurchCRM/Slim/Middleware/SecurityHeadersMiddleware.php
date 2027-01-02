<?php

namespace ChurchCRM\Slim\Middleware;

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Plugin\PluginManager;
use ChurchCRM\Utils\ContentSecurityPolicy;
use ChurchCRM\Utils\LoggerUtils;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Adds nosniff and no-store to every response, and the CSP and framing headers to an HTML response no template has already sent them on (Slim's own 404 page). Versions are never sent: the system ID identifies an install.
 */
class SecurityHeadersMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request)->withHeader('X-Content-Type-Options', 'nosniff');

        if (!$response->hasHeader('Cache-Control') && !str_contains($request->getUri()->getPath(), '/api/public')) {
            $response = $response->withHeader('Cache-Control', 'no-store');
        }

        return self::withContentSecurityPolicy($response);
    }

    private static function withContentSecurityPolicy(ResponseInterface $response): ResponseInterface
    {
        if (!str_starts_with(strtolower($response->getHeaderLine('Content-Type')), 'text/html') || $response->hasHeader('Content-Security-Policy')) {
            return $response;
        }
        foreach (headers_list() as $sent) {
            if (stripos($sent, 'Content-Security-Policy') === 0) {
                return $response;
            }
        }

        try {
            PluginManager::init(SystemURLs::getDocumentRoot() . '/plugins');
            foreach (ContentSecurityPolicy::headers() as $name => $value) {
                $response = $response->withHeader($name, $value);
            }
        } catch (\Throwable $e) {
            // Before install there is no configuration to build the policy from.
            LoggerUtils::getAppLogger()->debug('CSP not added to HTML response', ['error' => $e->getMessage()]);
        }

        return $response;
    }
}
