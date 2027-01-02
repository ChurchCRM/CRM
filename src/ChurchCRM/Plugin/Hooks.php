<?php

namespace ChurchCRM\Plugin;

/**
 * Defines all available hook points in ChurchCRM.
 *
 * This class serves as documentation for plugin developers
 * and provides constants for hook names to prevent typos.
 */
final class Hooks
{
    // =========================================================================
    // Person Hooks
    // =========================================================================
    /**
     * Action: Called after a person is created.
     * Receives: Person $person
     */
    public const string PERSON_CREATED = 'person.created';

    /**
     * Action: Called after a person is updated.
     * Receives: Person $person, array $oldData
     */
    public const string PERSON_UPDATED = 'person.updated';

    /**
     * Action: Called after a person is deleted.
     * Receives: int $personId, array $personData
     */
    public const string PERSON_DELETED = 'person.deleted';

    // =========================================================================
    // Family Hooks
    // =========================================================================

    /**
     * Action: Called after a family is created.
     * Receives: Family $family
     */
    public const string FAMILY_CREATED = 'family.created';

    /**
     * Action: Called after a family is updated.
     * Receives: Family $family, array $oldData
     */
    public const string FAMILY_UPDATED = 'family.updated';

    /**
     * Action: Called after a family is deleted.
     * Receives: int $familyId, array $familyData
     */
    public const string FAMILY_DELETED = 'family.deleted';

    // =========================================================================
    // Financial Hooks
    // =========================================================================

    /**
     * Action: Called once for each new pledge or payment row; an edit that keeps a row does not fire it.
     * Receives: Pledge $pledge
     */
    public const string DONATION_RECEIVED = 'donation.received';

    /**
     * Action: Called once after a new payment group is recorded, whatever recorded it.
     * Receives: string $groupKey, Pledge[] $rows (one per fund)
     */
    public const string GIFT_RECORDED = 'gift.recorded';

    /**
     * Action: Called after a deposit slip is closed.
     * Receives: Deposit $deposit
     */
    public const string DEPOSIT_CLOSED = 'deposit.closed';

    // =========================================================================
    // Event Hooks
    // =========================================================================

    /**
     * Action: Called after an event is created.
     * Receives: Event $event
     */
    public const string EVENT_CREATED = 'event.created';

    /**
     * Action: Called after an event is updated.
     * Receives: Event $event, array $oldData
     *
     * $oldData is the event row as it was before this save, keyed by Propel
     * phpName (Id, Title, Type, Start, End, Desc, Text, InActive, ...). It is
     * only populated when a listener is registered for this hook — when
     * nothing listens, the snapshot query is skipped entirely.
     */
    public const string EVENT_UPDATED = 'event.updated';

    /**
     * Action: Called after an event is deleted.
     * Receives: int $eventId, array $eventData
     *
     * $eventData is the event row as it was immediately before deletion
     * (Event::toArray(), including PinnedCalendars), captured before the
     * child rows are cascade-deleted. Only populated when a listener is
     * registered for this hook.
     */
    public const string EVENT_DELETED = 'event.deleted';

    /**
     * Filter: Allow plugins to contribute additional system calendars.
     * Receives: SystemCalendar[] $calendars
     * Returns: SystemCalendar[] Modified array of system calendars
     */
    public const string SYSTEM_CALENDARS_REGISTER = 'systemcalendars.register';

    /**
     * Filter: Append configured geocoding services to the built-in providers.
     * Receives and returns: GeocoderProviderInterface[]
     */
    public const string GEOCODERS_REGISTER = 'geocoders.register';

    /**
     * Action: Called after a person checks in to an event.
     * Receives: EventAttend $attendance, Event $event, Person $person
     */
    public const string EVENT_CHECKIN = 'event.checkin';

    /**
     * Action: Called after a person checks out of an event.
     * Receives: EventAttend $attendance, Event $event, Person $person
     */
    public const string EVENT_CHECKOUT = 'event.checkout';

    // =========================================================================
    // Group Hooks
    // =========================================================================

    /**
     * Action: Called when a person joins a group.
     * Receives: Person2group2roleP2g2r $membership, Group $group, Person $person
     */
    public const string GROUP_MEMBER_ADDED = 'group.member.added';

    /**
     * Action: Called when a person leaves a group.
     * Receives: int $personId, Group $group
     */
    public const string GROUP_MEMBER_REMOVED = 'group.member.removed';

    // =========================================================================
    // UI/Menu Hooks
    // =========================================================================

    /**
     * Filter: Modify main menu items.
     * Receives: array $menuItems
     * Returns: array Modified menu items
     */
    public const string MENU_BUILDING = 'menu.building';


    /**
     * Action: Called during scheduled tasks (cron).
     * Receives: (none)
     */
    public const string CRON_RUN = 'cron.run';

    // =========================================================================
}
