<?php

namespace ChurchCRM\Slim\Middleware\Request\Auth;

use ChurchCRM\Authorization\PeopleSettingsAccess;

/** Person and family property lists: administrators, or people.settings.manage (#14933). */
class PeopleSettingsRoleAuthMiddleware extends BaseAuthRoleMiddleware
{
    protected function hasRole(): bool
    {
        return PeopleSettingsAccess::canManage($this->user);
    }

    protected function noRoleMessage(): string
    {
        return gettext('Access Denied');
    }

    protected function getRoleName(): string
    {
        return PeopleSettingsAccess::PERMISSION;
    }
}
