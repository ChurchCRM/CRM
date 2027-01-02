<?php

namespace ChurchCRM\Slim\Middleware\Request\Auth;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\Portal\Auth\PortalMemberUser;
use ChurchCRM\Slim\Middleware\BrowserRequestTrait;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\LoggerUtils;
use Laminas\Diactoros\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Interfaces\RouteInterface;
use Slim\Routing\RouteContext;

abstract class BaseAuthRoleMiddleware implements MiddlewareInterface
{
    use BrowserRequestTrait;

    protected User $user;

    public function process(Request $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            $this->user = AuthenticationManager::getCurrentUser();
        } catch (\Throwable $ex) {
            $logger = LoggerUtils::getAppLogger();
            $logger->warning('User authentication failed in role middleware', [
                'path' => $request->getUri()->getPath(),
                'method' => $request->getMethod(),
                'exception' => $ex->getMessage()
            ]);
            
            // Check if this is a browser request (not API)
            if ($this->isBrowserRequest($request)) {
                return $this->redirectToAccessDenied('Authentication');
            }
            
            $response = new Response();
            $errorBody = json_encode(SlimUtils::buildErrorPayload(gettext('No logged in user'), 401));
            $response->getBody()->write($errorBody);
            return $response->withStatus(401)->withHeader('Content-Type', 'application/json');
        }

        if (!$this->hasRole()) {
            $logger = LoggerUtils::getAppLogger();
            $route = $request->getAttribute(RouteContext::ROUTE);
            $logger->warning('User lacks required role', [
                'path' => $request->getUri()->getPath(),
                'method' => $request->getMethod(),
                'user' => $this->user->getUserName(),
                'required_role' => $this->noRoleMessage(),
                'route_pattern' => $route instanceof RouteInterface ? $route->getPattern() : null,
                'role_name' => $this->getRoleName(),
                'role_flags' => $this->roleFlags(),
            ]);
            
            // Check if this is a browser request (not API)
            if ($this->isBrowserRequest($request)) {
                return $this->redirectToAccessDenied($this->getRoleName());
            }
            
            $response = new Response();
            $errorBody = json_encode(SlimUtils::buildErrorPayload($this->noRoleMessage(), 403));
            $response->getBody()->write($errorBody);
            return $response->withStatus(403)->withHeader('Content-Type', 'application/json');
        }

        return $handler->handle($request);
    }

    private function roleFlags(): ?array
    {
        try {
            return [
                'isAdmin' => $this->user->isAdmin(),
                'isFinance' => $this->user->isFinanceEnabled(),
                'isEditRecords' => $this->user->isEditRecordsEnabled(),
                'isDeleteRecords' => $this->user->isDeleteRecordsEnabled(),
                'isManageGroups' => $this->user->isManageGroupsEnabled(),
                'canManageSundaySchool' => $this->user->canManageSundaySchool(),
                'isManageFundraisers' => $this->user->isManageFundraisersEnabled(),
                'isNotes' => $this->user->isNotesEnabled(),
                'isEmail' => $this->user->isEmailEnabled(),
                'canViewEvents' => $this->user->canViewEvents(),
                'canManageEvents' => $this->user->canManageEvents(),
                'canWriteEvents' => $this->user->canWriteEvents(),
                'isStaff' => !($this->user instanceof PortalMemberUser),
            ];
        } catch (\Throwable) {
            // An unavailable permission lookup must leave the denial response intact.
            return null;
        }
    }

    /**
     * Redirect to the access-denied page
     */
    protected function redirectToAccessDenied(string $role): ResponseInterface
    {
        $response = new Response();
        $redirectUrl = SystemURLs::getRootPath() . '/system/access-denied?role=' . urlencode($role);
        return $response->withStatus(302)->withHeader('Location', $redirectUrl);
    }

    abstract protected function hasRole();

    abstract protected function noRoleMessage(): string;
    
    /**
     * Get the role name for redirect (without "User must be" prefix)
     */
    protected function getRoleName(): string
    {
        return 'Admin'; // Default, subclasses should override
    }
}
