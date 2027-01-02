<?php

namespace ChurchCRM\Service;

use ChurchCRM\Exceptions\EventDeleteRefusedException;
use ChurchCRM\model\ChurchCRM\CalendarEvent;
use ChurchCRM\model\ChurchCRM\CalendarQuery;
use ChurchCRM\model\ChurchCRM\Event;
use ChurchCRM\model\ChurchCRM\EventAttendQuery;
use ChurchCRM\model\ChurchCRM\EventAudience;
use ChurchCRM\model\ChurchCRM\EventQuery;
use ChurchCRM\model\ChurchCRM\EventType;
use ChurchCRM\model\ChurchCRM\EventTypeQuery;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\KioskAssignmentQuery;
use ChurchCRM\model\ChurchCRM\LocationQuery;
use ChurchCRM\model\ChurchCRM\Map\EventTableMap;
use ChurchCRM\Plugin\Hook\HookManager;
use ChurchCRM\Plugin\Hooks;
use ChurchCRM\Utils\LoggerUtils;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Collection\Collection;
use Propel\Runtime\Connection\ConnectionInterface;
use InvalidArgumentException;
use Propel\Runtime\Propel;

/**
 * Service for managing event business logic, including bulk repeat event creation.
 *
 * This is the **only** recurring-event generator in the codebase. Both HTTP entry
 * points — POST /api/events/repeat and POST /api/events/generate-recurring — and the
 * repeat-event editor UI funnel through createRecurringEvents(), so the same input
 * always produces the same dates, the same times and the same duplicate handling
 * (issue #9735).
 *
 * Documented, shared policy:
 *
 * - **Cap** — a single call creates at most self::MAX_REPEAT_OCCURRENCES events.
 *   The cap is expressed in occurrences rather than calendar span because that is
 *   the unit that bounds the actual work (rows written in one request) and it is
 *   meaningful for every recurrence type — a calendar horizon short enough to
 *   protect weekly recurrence would make yearly recurrence pointless.
 * - **Recurrence** — a caller-supplied recurType wins and its day fields fall back
 *   to the event type's defaults, then to the legacy literals (Sunday / 1st / 01-01).
 *   The week of the month (monthly-weekday) has no event-type default: the caller
 *   must supply it.
 *   When no recurType is supplied it is read from the event type, which must then
 *   also supply the matching day field; an incomplete event type is rejected rather
 *   than silently defaulted.
 * - **Title** — a caller-supplied title is used verbatim for every occurrence.
 *   Otherwise each occurrence is titled "<Event type name> — <M j, Y>".
 * - **Times** — caller-supplied startTime/endTime win; otherwise startTime comes
 *   from the event type's default start time (falling back to 09:00) and endTime is
 *   one hour after startTime. A derived end time that crosses midnight (start at
 *   23:xx) lands on the following calendar day rather than wrapping back to 00:xx
 *   on the occurrence date itself.
 * - **Idempotency** — with skipExisting, an occurrence date that already has an
 *   active event of the same type is skipped instead of duplicated. The key is
 *   (event type, calendar date), so re-running the same request creates nothing.
 *   The whole series is written in one transaction and the existence check is a
 *   locking read, so two concurrent calls for the same event type serialise
 *   instead of both passing the check and inserting duplicates.
 */
class EventService
{
    /**
     * Hard cap on the number of events a single createRecurringEvents() call can
     * generate. Prevents a wide date range (e.g. weekly for 10 years) from
     * creating thousands of rows in one request and locking the table.
     *
     * This is the one cap for both HTTP entry points (#9735). 366 is "at most a
     * year of daily occurrences".
     */
    public const MAX_REPEAT_OCCURRENCES = 366;

    /**
     * Fallback start time when neither the caller nor the event type supplies one.
     */
    private const string DEFAULT_START_TIME = '09:00:00';

    private readonly RecurrenceDateGenerator $recurrenceDateGenerator;

    public function __construct(?RecurrenceDateGenerator $recurrenceDateGenerator = null)
    {
        $this->recurrenceDateGenerator = $recurrenceDateGenerator ?? new RecurrenceDateGenerator();
    }

    /**
     * Create a series of repeat events and return just the created IDs.
     *
     * Thin wrapper over createRecurringEvents() kept for callers that only care
     * about the IDs (the repeat-event editor and POST /api/events/repeat).
     *
     * @param array{
     *   title?: string|null,
     *   typeId: int,
     *   desc?: string,
     *   text?: string,
     *   startTime?: string|null,
     *   endTime?: string|null,
     *   recurType?: string|null,
     *   recurDOW?: string|null,
     *   recurDOM?: int|null,
     *   recurDOY?: string|null,
     *   recurWOM?: int|null,
     *   rangeStart: string,
     *   rangeEnd: string,
     *   linkedGroupId?: int,
     *   place?: array{LocationId?: ?int, Room?: ?string, URL?: ?string},
     *   ministryId?: int|null,
     *   pinnedCalendars?: int[],
     *   inactive?: int,
     *   skipExisting?: bool
     * } $data Event template and recurrence parameters. `ministryId` sets
     *   `event_ministry_id` on every event (D24); authorizing it is the caller's.
     *
     * @return int[] Array of created event IDs
     *
     * @throws \InvalidArgumentException if event type is invalid or date range is invalid
     */
    public function createRepeatEvents(array $data): array
    {
        return array_column($this->createRecurringEvents($data)['events'], 'id');
    }

    /**
     * Create a series of events for every occurrence of a recurrence within a range.
     *
     * Generates individual Event records so each occurrence is independently
     * editable after creation. See the class docblock for the title / time /
     * recurrence / idempotency / cap rules, which are identical for every caller.
     *
     * @param array<string, mixed> $data Same shape as createRepeatEvents()
     *
     * @return array{events: array<int, array{id: int, title: string, date: string}>, skipped: int}
     *
     * @throws \InvalidArgumentException if event type is invalid or date range is invalid
     */
    public function createRecurringEvents(array $data): array
    {
        $type = EventTypeQuery::create()->findOneById((int) ($data['typeId'] ?? 0));
        if ($type === null) {
            throw new \InvalidArgumentException(gettext('Invalid event type ID'));
        }

        // Explicit catch so a malformed date string returns 400 instead of
        // bubbling up as a 500.
        try {
            $rangeStart = new \DateTime($data['rangeStart'] ?? '');
            $rangeStart->setTime(0, 0, 0);
            $rangeEnd = new \DateTime($data['rangeEnd'] ?? '');
            $rangeEnd->setTime(23, 59, 59);
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException(gettext('Invalid date format for rangeStart or rangeEnd'), previous: $e);
        }

        if ($rangeStart > $rangeEnd) {
            throw new \InvalidArgumentException(gettext('Range start must be before range end.'));
        }

        [$recurType, $dow, $dom, $doy, $wom] = $this->resolveRecurrence($data, $type);

        // Normalize start/end time to HH:MM:SS so we don't end up appending
        // ":00" to a string that already includes seconds (e.g. "09:00:00"
        // → "09:00:00:00" which would be an invalid timestamp).
        $startTime = $this->resolveStartTime($data, $type);
        [$endTime, $endsNextDay] = $this->resolveEndTime($data, $startTime);

        $title = trim((string) ($data['title'] ?? ''));
        $desc = $data['desc'] ?? '';
        $text = $data['text'] ?? '';
        $inactive = (int) ($data['inactive'] ?? 0);
        $linkedGroupId = (int) ($data['linkedGroupId'] ?? 0);
        $ministryId = (int) ($data['ministryId'] ?? 0);
        $skipExisting = (bool) ($data['skipExisting'] ?? false);
        $typeId = (int) $type->getId();
        if ($linkedGroupId > 0 && !GroupQuery::create()->filterById($linkedGroupId)->exists()) {
            throw new InvalidArgumentException(gettext('Group not found'));
        }

        $calendarIds = [];
        if (!empty($data['pinnedCalendars'])) {
            $calendarIds = CalendarQuery::create()
                ->filterById($data['pinnedCalendars'], Criteria::IN)
                ->select('Id')
                ->find()
                ->toArray();
            if (count($calendarIds) !== count(array_unique($data['pinnedCalendars']))) {
                throw new InvalidArgumentException(gettext('invalid calendar pinning'));
            }
        }

        $occurrenceDates = $this->generateOccurrenceDates(
            $recurType,
            $dow,
            $dom,
            $doy,
            $rangeStart,
            $rangeEnd,
            $wom
        );

        if (count($occurrenceDates) > self::MAX_REPEAT_OCCURRENCES) {
            throw new \InvalidArgumentException(sprintf(
                gettext('Too many occurrences (%d) — narrow the date range. Maximum allowed: %d'),
                count($occurrenceDates),
                self::MAX_REPEAT_OCCURRENCES
            ));
        }

        $created = [];

        $createdEvents = [];
        $skipped = 0;

        // One transaction for the whole series: the existence check below is a
        // locking read, so the check and the insert it guards cannot interleave
        // with a concurrent call for the same event type (#9735). It also makes
        // a series all-or-nothing instead of leaving a half-written run behind.
        $con = Propel::getWriteConnection(EventTableMap::DATABASE_NAME);
        $con->beginTransaction();

        try {
            foreach ($occurrenceDates as $occurrenceDate) {
                $date = $occurrenceDate->format('Y-m-d');

                if ($skipExisting && $this->hasEventOnDate($typeId, $date, $con)) {
                    $skipped++;
                    continue;
                }

                $eventTitle = $title !== ''
                    ? $title
                    : $type->getName() . ' — ' . $occurrenceDate->format('M j, Y');

                $event = new Event();
                $event->setTitle($eventTitle);
                $event->setEventType($type);
                $event->setDesc($desc);
                $event->setText($text);
                $event->setStart($date . ' ' . $startTime);
                $event->setEnd($this->occurrenceEnd($occurrenceDate, $endTime, $endsNextDay));
                $event->setInActive($inactive);
                if ($ministryId > 0) {
                    $event->setMinistryId($ministryId);
                }
                $this->applyPlace($event, $data['place'] ?? []);

                // Always pass the transaction's connection: a default read
                // connection could not see these uncommitted rows.
                $event->save($con);
                $event->reload(false, $con);
                $eventId = $event->getId();

                // Join rows are written directly: sharing one Calendar collection
                // across every event makes each save cascade through all earlier ones.
                foreach ($calendarIds as $calendarId) {
                    $pin = new CalendarEvent();
                    $pin->setCalendarId((int) $calendarId);
                    $pin->setEventId((int) $eventId);
                    $pin->save($con);
                }

                if ($linkedGroupId > 0) {
                    $this->linkGroup((int) $eventId, $linkedGroupId, $con);
                }

                $created[] = [
                    'id' => $eventId,
                    'title' => $eventTitle,
                    'date' => $date,
                ];
                $createdEvents[] = $event;
            }

            $con->commit();
        } catch (\Throwable $e) {
            $con->rollBack();

            throw $e;
        }

        // Bulk creation is still creation — a plugin listening on
        // event.created must see every occurrence, not just the events made
        // one at a time through newEvent()/quickCreateEvent(). Dispatched after
        // the commit so a listener reading on the default connection sees the
        // rows, and only when the whole series was written (a rollback above
        // creates nothing, so nothing is announced).
        foreach ($createdEvents as $createdEvent) {
            HookManager::doAction(Hooks::EVENT_CREATED, $createdEvent);
        }

        return [
            'events' => $created,
            'skipped' => $skipped,
        ];
    }

    /**
     * Create one event: the single-event half of the calendar's write path, shared by
     * POST /api/events and a ministry's New event (D24) so both write the same row.
     *
     * Validation and authorization are the caller's. The row, its calendar pins and its
     * Linked Group are written in one transaction, which nests into the caller's own.
     * Plugin hooks are the caller's too: only it knows when its transaction commits.
     *
     * @param array{
     *   title: string,
     *   desc?: string,
     *   text?: string,
     *   start: string,
     *   end: string,
     *   inactive?: int|null,
     *   ministryId?: int|null,
     *   calendars?: Collection,
     *   linkedGroupId?: int
     * } $data `start`/`end` are "Y-m-d H:i:s" wall-clock values; a null `inactive`
     *   leaves the column's default; `calendars` holds the Calendar rows to pin
     */
    public function createEvent(EventType $type, array $data): Event
    {
        $con = Propel::getWriteConnection(EventTableMap::DATABASE_NAME);
        $con->beginTransaction();

        try {
            $event = new Event();
            $event->setTitle($data['title']);
            $event->setEventType($type);
            $event->setDesc($data['desc'] ?? '');
            $event->setText($data['text'] ?? '');
            $event->setStart($data['start']);
            $event->setEnd($data['end']);
            if (isset($data['inactive'])) {
                $event->setInActive((int) $data['inactive']);
            }
            $event->setMinistryId($data['ministryId'] ?? null);
            $this->applyPlace($event, $data['place'] ?? []);
            if (isset($data['calendars'])) {
                $event->setCalendars($data['calendars']);
            }
            $event->save($con);

            if (array_key_exists('offeringAmount', $data) && $data['offeringAmount'] !== null) {
                EventQuery::create()
                    ->filterById($event->getId())
                    ->update(['OfferingAmount' => $data['offeringAmount']], $con);
            }

            $linkedGroupId = (int) ($data['linkedGroupId'] ?? 0);
            if ($linkedGroupId > 0) {
                $this->linkGroup((int) $event->getId(), $linkedGroupId, $con);
            }

            $con->commit();
        } catch (\Throwable $e) {
            $con->rollBack();

            throw $e;
        }

        return $event;
    }

    /**
     * Validate and normalize an optional event offering amount (DECIMAL(10,2), non-negative).
     *
     * @throws InvalidArgumentException when the value is not a valid non-negative decimal amount
     */
    public static function normalizeOfferingAmount(mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        if (!is_scalar($raw) || is_bool($raw)) {
            throw new InvalidArgumentException(gettext('Enter a valid non-negative offering amount'));
        }
        $trimmed = trim((string) $raw);
        if ($trimmed === '') {
            return null;
        }
        if (preg_match('/^\d+(\.\d{1,2})?$/', $trimmed) !== 1) {
            throw new InvalidArgumentException(gettext('Enter a valid non-negative offering amount'));
        }
        $value = (float) $trimmed;
        if ($value >= 100000000.0) {
            throw new InvalidArgumentException(gettext('Enter a valid non-negative offering amount'));
        }

        return number_format($value, 2, '.', '');
    }

    /**
     * Checked place, room and link from request input. Keys the input leaves out stay out.
     * A place must be active unless the event already uses it.
     *
     * @param array<string, mixed> $input
     * @return array{LocationId?: ?int, Room?: ?string, URL?: ?string}
     *
     * @throws InvalidArgumentException
     */
    public function placeFields(array $input, ?Event $current = null): array
    {
        $fields = [];
        if (array_key_exists('LocationId', $input)) {
            $locationId = filter_var($input['LocationId'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($locationId === false) {
                throw new InvalidArgumentException(gettext('Choose a place from the list.'));
            }
            if ($locationId !== 0 && $locationId !== (int) $current?->getLocationId()) {
                $place = LocationQuery::create()->findPk($locationId);
                if ($place === null || !$place->getIsActive()) {
                    throw new InvalidArgumentException(gettext('Choose a place from the list.'));
                }
            }
            $fields['LocationId'] = $locationId ?: null;
        }
        if (array_key_exists('Room', $input)) {
            $room = trim((string) ($input['Room'] ?? ''));
            if (mb_strlen($room) > 100) {
                throw new InvalidArgumentException(gettext('Room must be 100 characters or fewer.'));
            }
            $fields['Room'] = $room === '' ? null : $room;
        }
        if (array_key_exists('URL', $input)) {
            $url = trim((string) ($input['URL'] ?? ''));
            if ($url !== '' && preg_match('#^https?://\S+$#i', $url) !== 1) {
                throw new InvalidArgumentException(gettext('Link must start with http:// or https://'));
            }
            $fields['URL'] = $url === '' ? null : $url;
        }

        return $fields;
    }

    /** @param array{LocationId?: ?int, Room?: ?string, URL?: ?string} $fields from placeFields() */
    public function applyPlace(Event $event, array $fields): void
    {
        foreach ($fields as $field => $value) {
            $event->{'set' . $field}($value);
        }
    }

    /**
     * Why core refuses to delete this event, or null: people are still checked in to it
     * while it is open, or a kiosk is assigned to it.
     */
    public function deleteRefusal(Event $event, ?ConnectionInterface $con = null): ?string
    {
        $eventId = (int) $event->getId();

        if (!$event->getInActive()) {
            $checkedInCount = EventAttendQuery::create()
                ->filterByEventId($eventId)
                ->filterByCheckinDate(null, Criteria::NOT_EQUAL)
                ->filterByCheckoutDate(null, Criteria::EQUAL)
                ->count($con);
            if ($checkedInCount > 0) {
                return sprintf(gettext('Cannot delete event: %d people are currently checked in.'), $checkedInCount);
            }
        }

        if (KioskAssignmentQuery::create()->filterByEventId($eventId)->exists($con)) {
            return gettext('Cannot delete event: event is currently assigned to a kiosk.');
        }

        return null;
    }

    /**
     * Delete an event the way `DELETE /api/events/{id}` does. Authorization is the caller's.
     *
     * The event row is locked for the check and the delete. Check-in and kiosk
     * assignment take that same lock, so a write they have already accepted is
     * still there when the refusal runs.
     *
     * @throws EventDeleteRefusedException carrying `deleteRefusal()`'s reason
     */
    public function deleteEvent(Event $event, ?ConnectionInterface $con = null): void
    {
        $ownTransaction = $con === null;
        if ($ownTransaction) {
            $con = Propel::getWriteConnection(EventTableMap::DATABASE_NAME);
            $con->beginTransaction();
        }

        try {
            $locked = EventQuery::create()
                ->filterById((int) $event->getId())
                ->lockForUpdate()
                ->findOne($con);
            if ($locked === null) {
                if ($ownTransaction) {
                    $con->commit();
                }

                return;
            }

            $refusal = $this->deleteRefusal($locked, $con);
            if ($refusal !== null) {
                if ($ownTransaction) {
                    $con->rollBack();
                }

                throw new EventDeleteRefusedException($refusal);
            }

            $locked->delete($con);
            if ($ownTransaction) {
                $con->commit();
            }
        } catch (EventDeleteRefusedException $e) {
            throw $e;
        } catch (\Throwable $e) {
            if ($ownTransaction) {
                $con->rollBack();
            }

            throw $e;
        }
    }

    /**
     * What deleting these events would do: per event its title, start, attendance records
     * that go with it, and the refusal (if any). Unknown ids are skipped.
     *
     * @param int[] $ids
     *
     * @return array{events: list<array{id: int, title: string, start: ?string, attendance: int, refusal: ?string}>, attendanceTotal: int, refusedCount: int}
     */
    public function deleteImpact(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map(intval(...), $ids), static fn (int $id): bool => $id > 0)));
        $events = [];
        $attendanceTotal = 0;
        $refusedCount = 0;

        if ($ids !== []) {
            foreach (EventQuery::create()->filterById($ids, Criteria::IN)->orderByStart()->find() as $event) {
                $attendance = EventAttendQuery::create()->filterByEventId((int) $event->getId())->count();
                $refusal = $this->deleteRefusal($event);
                $attendanceTotal += $attendance;
                $refusedCount += $refusal === null ? 0 : 1;
                $events[] = [
                    'id'         => (int) $event->getId(),
                    'title'      => (string) $event->getTitle(),
                    'start'      => $event->getStart('Y-m-d H:i:s'),
                    'attendance' => $attendance,
                    'refusal'    => $refusal,
                ];
            }
        }

        return ['events' => $events, 'attendanceTotal' => $attendanceTotal, 'refusedCount' => $refusedCount];
    }

    /**
     * Delete a selection of events all-or-nothing: if any event is refused, none is deleted.
     * Writes one audit line naming the actor and every event removed. Authorization is the caller's.
     *
     * @param int[] $ids
     *
     * @throws EventDeleteRefusedException listing the refused events
     *
     * @return int number of events deleted
     */
    public function deleteEvents(array $ids, string $actorName): int
    {
        $ids = array_values(array_unique(array_filter(array_map(intval(...), $ids), static fn (int $id): bool => $id > 0)));
        sort($ids);
        if ($ids === []) {
            return 0;
        }

        $auditEvents = [];
        $attendanceTotal = 0;
        $con = Propel::getWriteConnection(EventTableMap::DATABASE_NAME);
        $con->beginTransaction();

        try {
            // Id order matches check-in and kiosk assignment, so the locks cannot deadlock.
            $events = EventQuery::create()
                ->filterById($ids, Criteria::IN)
                ->orderById()
                ->lockForUpdate()
                ->find($con);

            $reasons = [];
            foreach ($events as $event) {
                $refusal = $this->deleteRefusal($event, $con);
                $attendanceTotal += EventAttendQuery::create()
                    ->filterByEventId((int) $event->getId())
                    ->count($con);
                if ($refusal !== null) {
                    $reasons[] = $event->getTitle() . ': ' . $refusal;
                }
                $auditEvents[] = [
                    'id'    => (int) $event->getId(),
                    'title' => (string) $event->getTitle(),
                    'start' => $event->getStart('Y-m-d H:i:s'),
                ];
            }

            if ($reasons !== []) {
                $con->rollBack();

                throw new EventDeleteRefusedException(implode(' ', $reasons));
            }

            foreach ($events as $event) {
                $event->delete($con);
            }
            $con->commit();
        } catch (EventDeleteRefusedException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $con->rollBack();

            throw $e;
        }

        if ($auditEvents === []) {
            return 0;
        }

        LoggerUtils::getAppLogger()?->info('Events bulk deleted', [
            'actor'      => $actorName,
            'count'      => count($auditEvents),
            'attendance' => $attendanceTotal,
            'events'     => array_map(
                static fn (array $row): string => $row['id'] . ' ' . $row['title'] . ' (' . ($row['start'] ?? 'no date') . ')',
                $auditEvents
            ),
        ]);

        return count($auditEvents);
    }

    private function linkGroup(int $eventId, int $groupId, ConnectionInterface $con): void
    {
        $audience = new EventAudience();
        $audience->setEventId($eventId);
        $audience->setGroupId($groupId);
        $audience->save($con);
    }

    /**
     * Resolve the recurrence pattern from the caller's input and the event type.
     *
     * A caller-supplied recurType wins, and its day fields fall back to the event
     * type's defaults and then to the legacy literals. When the recurrence itself
     * comes from the event type, the event type must be complete — silently
     * defaulting a mis-configured type to "Sundays" would create the wrong events.
     *
     * @param array<string, mixed> $data
     * @return array{0: string, 1: string|null, 2: int|null, 3: string|null, 4: int|null} recurType, dow, dom, doy, wom
     *
     * @throws \InvalidArgumentException when the event type's recurrence is incomplete
     */
    private function resolveRecurrence(array $data, EventType $type): array
    {
        $callerRecurType = isset($data['recurType']) && $data['recurType'] !== ''
            ? (string) $data['recurType']
            : null;

        $recurType = $callerRecurType ?? ($type->getDefRecurType() ?: 'none');
        if ($recurType === 'none' || $recurType === '') {
            throw new \InvalidArgumentException(gettext('Event type has no recurrence pattern configured'));
        }

        $typeIsSource = $callerRecurType === null;

        $dow = $this->firstNonEmptyString($data['recurDOW'] ?? null, $type->getDefRecurDOW());
        if ($recurType === RecurrenceDateGenerator::RECUR_WEEKLY || $recurType === RecurrenceDateGenerator::RECUR_MONTHLY_WEEKDAY) {
            if ($dow === null && $typeIsSource) {
                throw new \InvalidArgumentException(gettext('Event type has no day-of-week configured for weekly recurrence'));
            }
            $dow ??= 'Sunday';
        }

        $dom = isset($data['recurDOM']) && (int) $data['recurDOM'] > 0
            ? (int) $data['recurDOM']
            : (int) $type->getDefRecurDOM();
        if ($recurType === RecurrenceDateGenerator::RECUR_MONTHLY) {
            if ($dom < 1 || $dom > 31) {
                if ($typeIsSource) {
                    throw new \InvalidArgumentException(gettext('Event type has no valid day-of-month configured for monthly recurrence'));
                }
                $dom = 1;
            }
        }

        $doy = $this->firstNonEmptyString($data['recurDOY'] ?? null, $this->formatDefRecurDoy($type));
        if ($recurType === RecurrenceDateGenerator::RECUR_YEARLY) {
            if ($doy === null && $typeIsSource) {
                throw new \InvalidArgumentException(gettext('Event type has no date configured for yearly recurrence'));
            }
            $doy ??= '01-01';
        }

        $wom = isset($data['recurWOM']) ? (int) $data['recurWOM'] : null;
        if ($recurType === RecurrenceDateGenerator::RECUR_MONTHLY_WEEKDAY && ($wom === null || $wom < 1 || $wom > 5)) {
            throw new \InvalidArgumentException(gettext('Choose the week of the month, from 1st to 5th'));
        }

        return [$recurType, $dow, $dom > 0 ? $dom : null, $doy, $wom];
    }

    /**
     * Generate all occurrence dates within a range based on recurrence settings.
     *
     * The single date-math entry point for every recurring-event caller; the math
     * itself lives in the event-free RecurrenceDateGenerator so other modules can
     * reuse it without dragging in event persistence.
     *
     * @param string      $recurType  One of: weekly, monthly, monthly-weekday, yearly
     * @param string|null $dow        Day of week name (e.g. "Sunday") — used when $recurType is 'weekly' or 'monthly-weekday'
     * @param int|null    $dom        Day of month (1–31) — used when $recurType is 'monthly'
     * @param string|null $doy        Month-day string in MM-DD format (e.g. "04-12") — used when $recurType is 'yearly'
     * @param \DateTime   $rangeStart Inclusive start of the date range
     * @param \DateTime   $rangeEnd   Inclusive end of the date range
     * @param int|null    $wom        Week of the month (1–5) — used when $recurType is 'monthly-weekday'
     *
     * @return \DateTime[]
     */
    private function generateOccurrenceDates(
        string $recurType,
        ?string $dow,
        ?int $dom,
        ?string $doy,
        \DateTime $rangeStart,
        \DateTime $rangeEnd,
        ?int $wom = null
    ): array {
        return $this->recurrenceDateGenerator->generate($recurType, $dow, $dom, $doy, $rangeStart, $rangeEnd, $wom);
    }

    /**
     * Is there already an active event of this type on this calendar date?
     *
     * The shared skipExisting key: (event type, calendar date). Deliberately
     * ignores the time of day so a series regenerated with a different start time
     * still counts as "already there".
     *
     * Runs as a locking read (SELECT ... FOR UPDATE) on the caller's transaction
     * connection. With no unique constraint on (event type, date) in the schema,
     * the lock is what stops two concurrent generations of the same event type
     * from both seeing "nothing here" and both inserting: the range scanned on
     * the event_type index is gap-locked for the rest of the transaction.
     */
    private function hasEventOnDate(int $typeId, string $date, ConnectionInterface $con): bool
    {
        return EventQuery::create()
            ->filterByType($typeId)
            ->filterByStart($date . ' 00:00:00', Criteria::GREATER_EQUAL)
            ->filterByStart($date . ' 23:59:59', Criteria::LESS_EQUAL)
            ->filterByInActive(0)
            ->lockForUpdate()
            ->findOne($con) !== null;
    }

    /**
     * Full "Y-m-d H:i:s" end timestamp for one occurrence.
     *
     * The day roll-over is carried as a separate flag rather than being baked
     * into the time string, so a derived end that crosses midnight advances the
     * date instead of landing before its own start (#9735).
     */
    private function occurrenceEnd(\DateTime $occurrenceDate, string $endTime, bool $endsNextDay): string
    {
        $endDate = $endsNextDay
            ? (clone $occurrenceDate)->modify('+1 day')
            : $occurrenceDate;

        return $endDate->format('Y-m-d') . ' ' . $endTime;
    }

    /**
     * Caller start time, else the event type's default, else 09:00.
     *
     * @param array<string, mixed> $data
     */
    private function resolveStartTime(array $data, EventType $type): string
    {
        $callerTime = $this->firstNonEmptyString($data['startTime'] ?? null, null);
        if ($callerTime !== null) {
            return self::normalizeTime($callerTime);
        }

        // getDefStartTime() can return either a DateTime or a raw string
        // depending on the Propel codegen path — handle both safely.
        $defStartTime = $type->getDefStartTime();
        if ($defStartTime instanceof \DateTimeInterface) {
            return $defStartTime->format('H:i:s');
        }
        if (is_string($defStartTime) && $defStartTime !== '') {
            return self::normalizeTime($defStartTime);
        }

        return self::DEFAULT_START_TIME;
    }

    /**
     * Caller end time, else one hour after the start time.
     *
     * @param array<string, mixed> $data
     * @return array{0: string, 1: bool} the HH:MM:SS end time, and whether it
     *                                   falls on the day after the occurrence date
     */
    private function resolveEndTime(array $data, string $startTime): array
    {
        $callerTime = $this->firstNonEmptyString($data['endTime'] ?? null, null);
        if ($callerTime !== null) {
            // An explicit end time is used on the occurrence date itself, as it
            // always has been for POST /events/repeat.
            return [self::normalizeTime($callerTime), false];
        }

        // Anchor the "+1 hour" on a full datetime (fixed date, UTC, so no DST
        // shift can distort a pure wall-clock offset). Adding an hour to a
        // bare H:i:s and re-formatting as H:i:s silently drops the day
        // roll-over, which turned a 23:00 start into a 00:00 end on the *same*
        // date — i.e. end before start.
        $start = \DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s',
            '2000-01-01 ' . $startTime,
            new \DateTimeZone('UTC')
        );
        if ($start === false) {
            return ['10:00:00', false];
        }

        $end = $start->modify('+1 hour');

        return [$end->format('H:i:s'), $end->format('Y-m-d') !== '2000-01-01'];
    }

    /**
     * The event type's yearly recurrence day as an MM-DD string, or null.
     */
    private function formatDefRecurDoy(EventType $type): ?string
    {
        $doy = $type->getDefRecurDOY();
        if ($doy instanceof \DateTimeInterface) {
            return $doy->format('m-d');
        }
        if (is_string($doy) && $doy !== '') {
            // Stored as a DATE ("2016-04-12") in some installs; keep only MM-DD.
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $doy);

            return $parsed !== false ? $parsed->format('m-d') : $doy;
        }

        return null;
    }

    /**
     * First of the two values that is a non-empty, trimmed string, else null.
     */
    private function firstNonEmptyString(mixed $preferred, mixed $fallback): ?string
    {
        foreach ([$preferred, $fallback] as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }

    /**
     * Normalize a time string to HH:MM:SS so the caller can safely concatenate
     * it with a date without worrying about whether the input had seconds.
     *
     * Accepts:
     *   - "9:00"      → "09:00:00"
     *   - "09:00"     → "09:00:00"
     *   - "09:00:00"  → "09:00:00"
     * Falls back to "09:00:00" for unparseable input.
     */
    private static function normalizeTime(string $time): string
    {
        $parsed = \DateTimeImmutable::createFromFormat('H:i:s', $time)
            ?: \DateTimeImmutable::createFromFormat('H:i', $time);
        if ($parsed === false) {
            return self::DEFAULT_START_TIME;
        }

        return $parsed->format('H:i:s');
    }
}
