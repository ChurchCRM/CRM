<?php

namespace ChurchCRM\Slim\Middleware\Request\Auth;

use ChurchCRM\Authorization\AuthorizationService;

final class PermissionRoleAuthMiddleware extends BaseAuthRoleMiddleware
{
    public function __construct(private readonly string $permission)
    {
    }

    protected function hasRole(): bool
    {
        return (new AuthorizationService())->can($this->user, $this->permission);
    }

    protected function noRoleMessage(): string
    {
        return gettext('Access Denied');
    }

    protected function getRoleName(): string
    {
        return $this->permission;
    }
}
