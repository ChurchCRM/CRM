<?php

namespace ChurchCRM\Slim\Middleware\Request\Auth;

use ChurchCRM\model\ChurchCRM\User;

/**
 * Coarse gate for event check-in/out and quick-create routes that serve both global event
 * managers (events.create) and Sunday School teachers (sundayschool.manage).
 *
 * Handlers behind this middleware enforce per-event access so callers without events.create
 * may only act on Sunday School class events.
 */
class AddEventsOrSundaySchoolRoleAuthMiddleware extends BaseAuthRoleMiddleware
{
    public function hasRole(): bool
    {
        return $this->user->canManageEvents()
            || (User::isEventsEnabled() && $this->user->canManageSundaySchoolEvents());
    }

    public function noRoleMessage(): string
    {
        return gettext('User must have AddEvent permission');
    }

    protected function getRoleName(): string
    {
        return 'AddEvent';
    }
}
