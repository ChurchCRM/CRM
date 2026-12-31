<?php

declare(strict_types=1);

namespace ChurchCRM\Slim\Middleware\Request\Auth;

final class ChurchRegisterReadRoleAuthMiddleware extends BaseAuthRoleMiddleware
{
    protected function hasRole(): bool
    {
        return $this->user->canReadChurchRegister();
    }

    protected function noRoleMessage(): string
    {
        return gettext('User must have permission to open the church register');
    }

    protected function getRoleName(): string
    {
        return 'people.register.read';
    }
}
