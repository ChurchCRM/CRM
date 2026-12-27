<?php

namespace ChurchCRM\Slim\Middleware\Request\Auth;

use ChurchCRM\Slim\SlimUtils;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The gate of the whole /finance app: whoever manages giving. Statement settings hold no giving, so
 * their page and API also open to whoever may change finance settings.
 */
class FinanceAppRoleAuthMiddleware extends FinanceRoleAuthMiddleware
{
    private bool $settingsRequest = false;

    public function process(Request $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // Decoded the way the router decodes it, so both read the same path.
        $this->settingsRequest = self::isSettingsPath(
            rawurldecode($request->getUri()->getPath()),
            SlimUtils::getBasePath('/finance'),
        );

        return parent::process($request, $handler);
    }

    public static function isSettingsPath(string $path, string $basePath): bool
    {
        return str_starts_with($path, $basePath . '/')
            && preg_match('#^/(statements/settings|api/config/[A-Za-z0-9]+)\z#', substr($path, strlen($basePath))) === 1;
    }

    protected function hasRole(): bool
    {
        return parent::hasRole() || ($this->settingsRequest && $this->user->isManageFinanceSettingsEnabled());
    }
}
