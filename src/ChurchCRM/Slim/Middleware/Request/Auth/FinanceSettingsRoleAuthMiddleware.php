<?php

namespace ChurchCRM\Slim\Middleware\Request\Auth;

class FinanceSettingsRoleAuthMiddleware extends AdminRoleAuthMiddleware
{
    protected function hasRole(): bool
    {
        return $this->user->isManageFinanceSettingsEnabled();
    }
}
