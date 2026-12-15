<?php

declare(strict_types=1);

namespace ChurchCRM\Slim\Middleware\Request\Auth;

final class ManagePlacesRoleAuthMiddleware extends BaseAuthRoleMiddleware
{
    protected function hasRole(): bool
    {
        return $this->user->isManagePlacesEnabled();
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
