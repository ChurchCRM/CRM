<?php

namespace ChurchCRM\Service;

use ChurchCRM\Authorization\AuthorizationService;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\User;

/**
 * A user's effective permissions, row by row, read from the same predicates the
 * route gates call, so each answer is what the user can actually do.
 */
class UserPermissionsService
{
    /**
     * @return list<array{group: string, rows: list<array{label: string, granted: bool, reason: ?string}>}>
     */
    public function getEffectivePermissions(User $user): array
    {
        $eventsOff = !User::isEventsEnabled();
        $notGranted = gettext('Not granted to this account');

        $everyLogin = gettext('Every login has this');

        $row = function (string $label, bool $granted, ?string $moduleOff = null, ?string $denied = null, ?string $because = null) use ($notGranted): array {
            return [
                'label' => $label,
                'granted' => $granted,
                'reason' => $granted ? $because : $moduleOff ?? $denied ?? $notGranted,
            ];
        };

        return [
            [
                'group' => gettext('People & Families'),
                'rows' => [
                    $row(gettext('View people and families'), (new AuthorizationService())->can($user, 'directory.read'), because: $everyLogin),
                    $row(gettext('Add people and families'), $user->isAddRecordsEnabled()),
                    $row(gettext('Edit people and families'), $user->isEditRecordsEnabled()),
                    $row(gettext('Delete people and families'), $user->isDeleteRecordsEnabled()),
                    $row(gettext('Notes'), $user->isNotesEnabled()),
                ],
            ],
            [
                'group' => gettext('Groups'),
                'rows' => [
                    $row(gettext('Manage Groups and Roles'), $user->isManageGroupsEnabled()),
                ],
            ],
            [
                'group' => gettext('Finance'),
                'rows' => [
                    $row(
                        gettext('Manage Donations and Finance'),
                        $user->isFinanceEnabled(),
                        $this->isOff('bEnabledFinance') ? gettext('Finance is turned off for this church') : null
                    ),
                    $row(
                        gettext('Change finance settings'),
                        $user->isManageFinanceSettingsEnabled(),
                        $this->isOff('bEnabledFinance') ? gettext('Finance is turned off for this church') : null
                    ),
                    $row(
                        gettext('Manage Fundraisers'),
                        $user->isManageFundraisersEnabled(),
                        $this->isOff('bEnabledFundraiser') ? gettext('Fundraisers are turned off for this church') : null
                    ),
                ],
            ],
            [
                'group' => gettext('Events'),
                'rows' => [
                    $row(
                        gettext('View events'),
                        $user->canViewEvents(),
                        $eventsOff ? gettext('Events are turned off for this church') : null,
                        because: $everyLogin
                    ),
                    $row(
                        gettext('Add and edit events'),
                        $user->canManageEvents(),
                        $eventsOff ? gettext('Events are turned off for this church') : null
                    ),
                ],
            ],
            [
                'group' => gettext('Places'),
                'rows' => [
                    $row(gettext('Manage places'), (new AuthorizationService())->can($user, 'places.manage')),
                ],
            ],
            [
                'group' => gettext('Email'),
                'rows' => [
                    $row(gettext('Email people and groups'), $user->isEmailEnabled()),
                    $row(gettext('Change email settings'), $user->isManageEmailSettingsEnabled()),
                ],
            ],
            [
                'group' => gettext('Volunteers'),
                'rows' => [
                    $row(gettext('Manage all ministries'), $user->isManageMinistriesEnabled()),
                    $row(gettext('Manage My Ministries'), $user->isManageMyMinistriesEnabled()),
                    $row(
                        gettext('Ministry coordinator'),
                        $user->isVolunteerCoordinatorEnabled(),
                        null,
                        $user->isManageMyMinistriesEnabled() ? gettext('No ministry assigned') : null
                    ),
                    $row(
                        gettext('Team leader'),
                        $user->isVolunteerTeamLeaderEnabled(),
                        null,
                        gettext('Not leading a volunteer team')
                    ),
                ],
            ],
        ];
    }

    private function isOff(string $flag): bool
    {
        return !SystemConfig::getBooleanValue($flag);
    }
}
