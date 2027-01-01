<?php

namespace ChurchCRM\Portal\Permissions;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Authorization\Scope;
use ChurchCRM\Portal\Auth\LoginAsPerson;
use ChurchCRM\Portal\PortalCalendarService;
use ChurchCRM\Portal\Permissions\Rules\DirectoryViewerRule;
use ChurchCRM\Portal\Permissions\Rules\EveryoneRule;
use ChurchCRM\Portal\Permissions\Rules\ExpenseApproverRule;
use ChurchCRM\Portal\Permissions\Rules\FamilyAdultRule;
use ChurchCRM\Portal\Permissions\Rules\HeadOfHouseholdRule;
use ChurchCRM\Portal\Permissions\Rules\TeamLeaderRule;

/**
 * The first catalog (member sign-in design §8.4) and the core rules (§8.3).
 * `portal.devices.manage` is added by row 7 for the Sign-in and devices page.
 */
final class CorePortalCapabilities
{
    public const string PROFILE_EDIT = 'portal.profile.edit';
    public const string DEVICES_MANAGE = 'portal.devices.manage';
    public const string FAMILY_VIEW = 'portal.family.view';
    public const string FAMILY_CONTACTS_VIEW = 'portal.family.contacts.view';
    public const string FAMILY_EDIT = 'portal.family.edit';
    public const string FAMILY_CONFIRM = 'portal.family.confirm';
    public const string CALENDAR_VIEW = 'portal.calendar.view';
    public const string DIRECTORY_VIEW = 'portal.directory.view';
    public const string VOLUNTEER_USE = 'portal.volunteer.use';
    public const string TEAM_MANAGE = 'volunteer.team.manage';
    public const string TEAM_SUBSTITUTES = 'volunteer.team.substitutes';
    public const string GIVING_PLEDGES = 'portal.giving.pledges';
    public const string GIVING_HOUSEHOLD = 'portal.giving.household';
    public const string EXPENSES_SUBMIT = 'portal.expenses.submit';
    public const string EXPENSES_APPROVE = 'portal.expenses.approve';

    public static function register(): void
    {
        $core = PortalCapability::OWNER_CORE;
        $calendarShared = static fn (): bool => PortalCalendarService::hasVisibleCalendars();
        $finance = static fn (): bool => SystemConfig::getBooleanValue('bEnabledFinance');
        // During Login as Person only an administrator with Finance sees expenses.
        $expenses = static fn (): bool => $finance() && (!LoginAsPerson::isActive() || LoginAsPerson::administrator()?->isFinanceEnabled() === true);

        foreach ([
            new PortalCapability(self::PROFILE_EDIT, gettext('Edit my details'), gettext('Change their own name, contact details and photo.'), $core),
            new PortalCapability(self::DEVICES_MANAGE, gettext('Manage my sign-in and devices'), gettext('See the devices and passkeys that sign them in, and sign out or remove any of them.'), $core),
            new PortalCapability(self::FAMILY_VIEW, gettext('See my family'), gettext('See the names and photos of the people in their family.'), $core, Scope::FAMILY),
            new PortalCapability(self::FAMILY_CONTACTS_VIEW, gettext('See family contact details'), gettext('See the email addresses and phone numbers of the people in their family.'), $core, Scope::FAMILY),
            new PortalCapability(self::FAMILY_EDIT, gettext('Change family details'), gettext('Change the family address and contact details, and add a family member for review.'), $core, Scope::FAMILY),
            new PortalCapability(self::FAMILY_CONFIRM, gettext('Confirm family details'), gettext('Tell the church office whether the family details are still right.'), $core, Scope::FAMILY),
            new PortalCapability(self::CALENDAR_VIEW, gettext('See the church calendar'), gettext('See the calendars the church shares with members, and subscribe to them.'), $core, Scope::NONE, null, $calendarShared),
            new PortalCapability(self::DIRECTORY_VIEW, gettext('See the member directory'), gettext('See the people the church lists in its directory, with the details the church chooses to share.'), $core, Scope::NONE, 'bPortalShowDirectory'),
            new PortalCapability(self::VOLUNTEER_USE, gettext('Volunteer'), gettext('See their volunteer schedule, sign up for open places and ask for a substitute.'), $core, Scope::NONE, 'bPortalShowVolunteer'),
            new PortalCapability(self::TEAM_MANAGE, gettext('Manage a team'), gettext('Run a volunteer team: positions, volunteers, schedules, staffing and headcounts.'), $core, Scope::TEAM, 'bPortalShowVolunteer'),
            new PortalCapability(self::TEAM_SUBSTITUTES, gettext('Decide substitute requests'), gettext('Approve or decline substitute requests for a volunteer team.'), $core, Scope::TEAM, 'bPortalShowVolunteer'),
            new PortalCapability(self::GIVING_PLEDGES, gettext('Record my pledges'), gettext('See their pledges and the gifts toward them, and record, change or end a pledge.'), $core, Scope::NONE, 'bPortalShowGiving', $finance),
            new PortalCapability(self::GIVING_HOUSEHOLD, gettext('Pledge for the household'), gettext('See the pledges and gifts recorded to the whole family, and pledge for it.'), $core, Scope::FAMILY, 'bPortalShowGiving', $finance),
            new PortalCapability(self::EXPENSES_SUBMIT, gettext('Ask to be paid back'), gettext('Send a receipt for something they bought for the church, and follow or cancel the request.'), $core, Scope::NONE, 'bPortalShowExpenses', $expenses),
            new PortalCapability(self::EXPENSES_APPROVE, gettext('Approve expenses'), gettext('Approve, send back or decline the requests in the expense categories they are responsible for.'), $core, Scope::NONE, 'bPortalShowExpenses', $expenses),
        ] as $capability) {
            PortalCapabilityRegistry::register($capability);
        }

        PortalCapabilityRegistry::registerRule(new EveryoneRule());
        PortalCapabilityRegistry::registerRule(new FamilyAdultRule());
        PortalCapabilityRegistry::registerRule(new TeamLeaderRule());
        PortalCapabilityRegistry::registerRule(new DirectoryViewerRule());
        PortalCapabilityRegistry::registerRule(new HeadOfHouseholdRule());
        PortalCapabilityRegistry::registerRule(new ExpenseApproverRule());
    }
}
