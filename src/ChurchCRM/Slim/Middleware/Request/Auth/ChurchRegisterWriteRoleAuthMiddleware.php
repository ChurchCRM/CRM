<?php

declare(strict_types=1);

namespace ChurchCRM\Slim\Middleware\Request\Auth;

final class ChurchRegisterWriteRoleAuthMiddleware extends BaseAuthRoleMiddleware
{
    protected function hasRole(): bool
    {
        return $this->user->canRecordRegisterEntries();
    }

    protected function noRoleMessage(): string
    {
        return gettext('User must have permission to record church register entries');
    }

    protected function getRoleName(): string
    {
        return 'people.register.update';
    }
}
