<?php

namespace ChurchCRM\model\ChurchCRM;

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Base\Event as BaseEvent;
use ChurchCRM\model\ChurchCRM\Map\EventTableMap;
use ChurchCRM\Plugin\Hook\HookManager;
use ChurchCRM\Plugin\Hooks;
use ChurchCRM\Volunteer\Service\VolunteerScheduleService;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Map\TableMap;
use Propel\Runtime\Propel;

/**
 * Skeleton subclass for representing a row from the 'events_event' table.
 *
 *
 *
 * You should add additional methods to this class to meet the
 * application requirements.  This class will only be generated as
 * long as it does not already exist in the output directory.
 */
class Event extends BaseEvent
{
    private bool $editable = true;

    /**
     * Calendar ids loaded for many events at once by preloadPinnedCalendarIds(), so that
     * toArray() on each of them does not run its own query. Null means "not preloaded".
     *
     * @var list<int>|null
     */
    private ?array $pinnedCalendarIds = null;

    /**
     * Snapshot of the persisted row, taken in preUpdate()/preDelete() and
     * handed to the EVENT_UPDATED / EVENT_DELETED listeners afterwards.
     *
     * Null means "nothing listening" — the snapshot query is skipped when no
     * plugin has registered for the hook, so installs with no plugins pay
     * nothing for this.
     *
     * @var array<string, mixed>|null
     */
    private ?array $hookDataSnapshot = null;

    private bool $startOrEndChanged = false;

    /**
     * Capture the pre-update state so EVENT_UPDATED can report what changed.
     *
     * select() is used rather than a normal find so the read bypasses object
     * hydration and the instance pool — findPk() would just hand back $this,
     * which already holds the new values. Runs on the save connection, inside
     * the same transaction, before doSave() writes the new row.
     */
    public function preUpdate(?ConnectionInterface $con = null): bool
    {
        $this->hookDataSnapshot = null;
        $this->startOrEndChanged = $this->isColumnModified(EventTableMap::COL_EVENT_START)
            || $this->isColumnModified(EventTableMap::COL_EVENT_END);

        if (HookManager::hasAction(Hooks::EVENT_UPDATED)) {
            $row = EventQuery::create()
                ->filterById((int) $this->getId())
                ->select('*')
                ->findOne($con);

            $this->hookDataSnapshot = is_array($row) ? self::toPhpNameKeys($row) : [];
        }

        return parent::preUpdate($con);
    }

    /**
     * Re-key a select('*') row from "Fully\Qualified\Model.PhpName" to just
     * "PhpName", so EVENT_UPDATED's $oldData matches the shape of
     * EVENT_DELETED's $eventData (which comes from toArray(TYPE_PHPNAME)).
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function toPhpNameKeys(array $row): array
    {
        $keyed = [];
        foreach ($row as $column => $value) {
            $lastDot = strrpos((string) $column, '.');
            $keyed[$lastDot === false ? $column : substr((string) $column, $lastDot + 1)] = $value;
        }

        return $keyed;
    }

    /**
     * Fire EVENT_UPDATED for every path that edits an event.
     *
     * This lives on the model rather than in the API routes because events are
     * updated from a lot of places — updateEvent(), setEventTime(),
     * setEventStatus() and closeStuckEvents() in the events API, the
     * /event/dashboard MVC action, and the kiosk flows. Propel calls
     * postUpdate() exactly once per save() of an existing row, so dispatching
     * here means every path fires the hook exactly once and no future caller
     * can forget to. For the same reason the Volunteer v2 occurrences anchored
     * to this event are moved to its new day here, in the save's transaction,
     * rather than from a hook listener: core registers no listeners of its own.
     */
    public function postUpdate(?ConnectionInterface $con = null): void
    {
        (new VolunteerScheduleService())->followEventDates((int) $this->getId(), $con, $this->startOrEndChanged);
        $this->startOrEndChanged = false;

        HookManager::doAction(Hooks::EVENT_UPDATED, $this, $this->hookDataSnapshot ?? []);
        $this->hookDataSnapshot = null;
    }

    /**
     * Preserve the hook snapshot before clearing event-owned records. Volunteer
     * occurrences survive event deletion through their SET NULL foreign key.
     */
    public function preDelete(?ConnectionInterface $con = null): bool
    {
        $eventId = (int) $this->getId();

        // Snapshot before the cascade below removes the child rows that
        // toArray() reads (PinnedCalendars), so EVENT_DELETED listeners see
        // the event as it actually was.
        $this->hookDataSnapshot = HookManager::hasAction(Hooks::EVENT_DELETED)
            ? $this->toArray()
            : null;

        CalendarEventQuery::create()->filterByEventId($eventId)->delete($con);
        EventAudienceQuery::create()->filterByEventId($eventId)->delete($con);
        EventAttendQuery::create()->filterByEventId($eventId)->delete($con);
        EventCountsQuery::create()->filterByEvtcntEventid($eventId)->delete($con);
        KioskAssignmentQuery::create()->filterByEventId($eventId)->delete($con);

        return parent::preDelete($con);
    }

    /**
     * Fire EVENT_DELETED for every path that removes an event.
     *
     * Same reasoning as postUpdate(): events are deleted from the events API
     * (DELETE /events/{id}) and from the /event/dashboard MVC action, and
     * Propel calls postDelete() exactly once per delete(), after the row is
     * gone but while the object still holds its column values.
     */
    public function postDelete(?ConnectionInterface $con = null): void
    {
        HookManager::doAction(Hooks::EVENT_DELETED, (int) $this->getId(), $this->hookDataSnapshot ?? []);
        $this->hookDataSnapshot = null;
    }

    /**
     * Load the pinned calendars of many events in one query per 1000 events. Call it before
     * toArray() on a list of events: without it each toArray() runs a query of its own.
     *
     * @param iterable<Event> $events
     */
    public static function preloadPinnedCalendarIds(iterable $events): void
    {
        $byId = [];
        foreach ($events as $event) {
            $event->pinnedCalendarIds = [];
            $byId[(int) $event->getId()] = $event;
        }

        foreach (array_chunk(array_keys($byId), 1000) as $chunk) {
            $rows = Base\CalendarEventQuery::create()
                ->filterByEventId($chunk)
                ->select([Map\CalendarEventTableMap::COL_EVENT_ID, Map\CalendarEventTableMap::COL_CALENDAR_ID])
                ->orderBy(Map\CalendarEventTableMap::COL_CALENDAR_ID)
                ->find();
            foreach ($rows as $row) {
                $byId[(int) $row[Map\CalendarEventTableMap::COL_EVENT_ID]]->pinnedCalendarIds[] = (int) $row[Map\CalendarEventTableMap::COL_CALENDAR_ID];
            }
        }
    }

    public function toArray(string $keyType = TableMap::TYPE_PHPNAME, bool $includeLazyLoadColumns = true, array $alreadyDumpedObjects = [], bool $includeForeignObjects = false): array
    {
        $array = parent::toArray($keyType, $includeLazyLoadColumns && $includeForeignObjects, $alreadyDumpedObjects, $includeForeignObjects);
        unset($array[EventTableMap::translateFieldName('OfferingAmount', TableMap::TYPE_PHPNAME, $keyType)]);
        $array['PinnedCalendars'] = $this->pinnedCalendarIds ?? array_map(intval(...), Base\CalendarEventQuery::create()
            ->filterByEventId($this->getId())
            ->select(Map\CalendarEventTableMap::COL_CALENDAR_ID)
            ->find()->toArray());
        $place = $this->getPlace();
        $array['PlaceName'] = $place === null ? '' : (string) $place->getLocationName();
        $array['PlaceLabel'] = $this->getPlaceLabel();

        return $array;
    }

    public function isEditable(): bool
    {
        return $this->editable;
    }

    public function setEditable(bool $editable): void
    {
        $this->editable = $editable;
    }

    public function checkInPerson(int $PersonId, ?int $CheckedInById = null, ?ConnectionInterface $con = null): array
    {
        $ownTransaction = $con === null;
        if ($ownTransaction) {
            $con = Propel::getWriteConnection(EventTableMap::DATABASE_NAME);
            $con->beginTransaction();
        }

        try {
            // Same row lock as event delete, held until this check-in commits.
            EventQuery::create()->filterById((int) $this->getId())->lockForUpdate()->findOne($con);

            $AttendanceRecord = EventAttendQuery::create()
                ->filterByEvent($this)
                ->filterByPersonId($PersonId)
                ->findOneOrCreate($con);

            $AttendanceRecord->setEvent($this)
            ->setPersonId($PersonId)
            ->setCheckinDate(date('Y-m-d H:i:s'))
            ->setCheckoutDate(null)
            ->setCheckoutId(null)
            ->setCheckinId($CheckedInById);

            $AttendanceRecord->save($con);
            if ($ownTransaction) {
                $con->commit();
            }
        } catch (\Throwable $e) {
            if ($ownTransaction) {
                $con->rollBack();
            }

            throw $e;
        }

        HookManager::doAction(Hooks::EVENT_CHECKIN, $AttendanceRecord, $this, $PersonId);

        return ['status' => 'success'];
    }

    public function checkOutPerson(int $PersonId, ?int $CheckedOutById = null): array
    {
        $AttendanceRecord = EventAttendQuery::create()
            ->filterByEvent($this)
            ->filterByPersonId($PersonId)
            ->filterByCheckinDate(null, Criteria::NOT_EQUAL)
            ->findOne();

        if ($AttendanceRecord === null) {
            return ['status' => 'not_checked_in'];
        }

        $AttendanceRecord->setEvent($this)
        ->setPersonId($PersonId)
        ->setCheckoutDate(date('Y-m-d H:i:s'))
        ->setCheckoutId($CheckedOutById);

        $AttendanceRecord->save();
        HookManager::doAction(Hooks::EVENT_CHECKOUT, $AttendanceRecord, $this, $PersonId);

        return ['status' => 'success'];
    }

    public function getViewURI(): string
    {
        return SystemURLs::getRootPath() . '/event/view/' . $this->getID();
    }

    public function setType($v)
    {
        return parent::setType((int) $v === 0 ? null : $v);
    }

    public function setLocationId($v)
    {
        return parent::setLocationId((int) $v === 0 ? null : $v);
    }

    public function setPrimaryContactPersonId($v)
    {
        return parent::setPrimaryContactPersonId((int) $v === 0 ? null : $v);
    }

    public function setSecondaryContactPersonId($v)
    {
        return parent::setSecondaryContactPersonId((int) $v === 0 ? null : $v);
    }

    public function getPlace(): ?Location
    {
        return $this->getLocationId() === null ? null : $this->getLocation();
    }

    /** Place name and room, for anyone who can see the event. */
    public function getPlaceLabel(): string
    {
        $place = $this->getPlace();

        return implode(' · ', array_filter([
            $place === null ? '' : trim((string) $place->getLocationName()),
            trim((string) $this->getRoom()),
        ], static fn (string $part): bool => $part !== ''));
    }

    /** Location text for a calendar feed anyone may subscribe to: a hidden address hides the place. */
    public function getFeedLocation(): string
    {
        $place = $this->getPlace();
        if ($place !== null && !$place->getShowAddress()) {
            return gettext('Contact the leader for more info');
        }
        $parts = [$this->getPlaceLabel()];
        if ($place !== null) {
            $parts[] = trim((string) $place->getLocationAddress());
            $parts[] = trim(implode(' ', array_filter([
                trim((string) $place->getLocationCity()),
                trim((string) $place->getLocationState()),
                trim((string) $place->getLocationZip()),
            ])));
        }

        return implode(', ', array_filter($parts, static fn (string $part): bool => $part !== ''));
    }

    /**
     * Whether this event belongs exclusively to Sunday School class(es).
     *
     * True when the event has at least one linked audience group and every linked
     * audience group is a Sunday School class, or when it has no linked audience
     * groups and its event type is linked to a Sunday School class.
     */
    public function isSundaySchoolClassEvent(): bool
    {
        $eventId = (int) $this->getId();
        if ($eventId > 0) {
            $audiences = EventAudienceQuery::create()
                ->filterByEventId($eventId)
                ->joinWithGroup()
                ->find();
            if ($audiences->count() > 0) {
                foreach ($audiences as $audience) {
                    $group = $audience->getGroup();
                    if ($group === null || !$group->isSundaySchool()) {
                        return false;
                    }
                }

                return true;
            }
        }

        $typeId = (int) $this->getType();
        if ($typeId > 0) {
            $eventType = EventTypeQuery::create()->findPk($typeId);
            if ($eventType !== null && $eventType->isSundaySchool()) {
                return true;
            }
        }

        return false;
    }
}
