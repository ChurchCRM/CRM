<?php

declare(strict_types=1);

namespace ChurchCRM\Slim\Middleware\Request\Auth;

use ChurchCRM\Authorization\AuthorizationService;

final class ManagePlacesRoleAuthMiddleware extends BaseAuthRoleMiddleware
{
    protected function hasRole(): bool
    {
        return (new AuthorizationService())->can($this->user, 'places.manage');
    }

    protected function noRoleMessage(): string
    {
        return gettext('User must have Manage places permission');
    }

    protected function getRoleName(): string
    {
        return 'Manage places';
    }
}
