<?php

namespace ChurchCRM\Slim\Middleware\Request\Auth;

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Interfaces\RouteInterface;
use Slim\Routing\RouteContext;

/**
 * Gate for /groups and /api/groups routes that serve both general group managers
 * (groups.manage) and Sunday School teachers (sundayschool.manage).
 *
 * Callers with only sundayschool.manage are refused whenever a matched route names a
 * non-Sunday-School group via its groupID or groupId parameter; collection and create
 * handlers additionally scope their queries and payloads.
 */
class ManageGroupOrSundaySchoolRoleAuthMiddleware extends BaseAuthRoleMiddleware
{
    private ?Request $currentRequest = null;

    public function process(Request $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $this->currentRequest = $request;
        try {
            return parent::process($request, $handler);
        } finally {
            $this->currentRequest = null;
        }
    }

    /** Per-group refusal that mirrors BaseAuthRoleMiddleware::redirectToAccessDenied('ManageGroups'). */
    public static function denyPage(ResponseInterface $response): ResponseInterface
    {
        return $response
            ->withStatus(302)
            ->withHeader('Location', SystemURLs::getRootPath() . '/system/access-denied?role=ManageGroups');
    }

    public function hasRole(): bool
    {
        if ($this->user->isManageGroupsEnabled()) {
            return true;
        }

        if (!$this->user->canManageSundaySchool()) {
            return false;
        }

        $route = $this->currentRequest?->getAttribute(RouteContext::ROUTE);
        if ($route instanceof RouteInterface) {
            $rawId = $route->getArgument('groupID') ?? $route->getArgument('groupId');
            if ($rawId !== null) {
                // Handlers cast the route id to int, so check the same group they load.
                $group = GroupQuery::create()->findPk((int) $rawId);
                if ($group !== null && !$group->isSundaySchool()) {
                    return false;
                }
            }
        }

        return true;
    }

    public function noRoleMessage(): string
    {
        return gettext('User must have ManageGroups permission');
    }

    protected function getRoleName(): string
    {
        return 'ManageGroups';
    }
}
