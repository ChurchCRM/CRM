<?php

namespace ChurchCRM\Portal;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\EventQuery;
use ChurchCRM\model\ChurchCRM\VolunteerAssignment;
use ChurchCRM\model\ChurchCRM\VolunteerAssignmentQuery;
use ChurchCRM\model\ChurchCRM\VolunteerOccurrence;
use ChurchCRM\model\ChurchCRM\VolunteerOccurrenceQuery;
use ChurchCRM\model\ChurchCRM\VolunteerPositionQuery;
use ChurchCRM\model\ChurchCRM\VolunteerScheduleQuery;
use ChurchCRM\model\ChurchCRM\VolunteerTeamQuery;
use ChurchCRM\Portal\Permissions\CorePortalCapabilities;
use ChurchCRM\Portal\Permissions\PortalAuthorizationService;
use ChurchCRM\Volunteer\Service\VolunteerScheduleService;
use DateTimeImmutable;
use DateTimeInterface;
use Propel\Runtime\ActiveQuery\Criteria;

/**
 * A member's own serving dates, shaped as PortalCalendarFeed entries.
 *
 * Only what a calendar entry needs leaves here: the position, the team, the
 * time and the place. Comments, notes and other volunteers' names stay in the
 * portal.
 */
final class PortalServingFeed
{
    private const array SHOWN_STATUSES = [
        VolunteerAssignment::STATUS_ACCEPTED,
        VolunteerAssignment::STATUS_PENDING,
        VolunteerAssignment::STATUS_COMPLETED,
    ];

    /** Whether this person may carry serving dates in their feed right now. */
    public static function isAvailableTo(int $personId): bool
    {
        $authz = new PortalAuthorizationService();

        return $authz->decideForPerson($personId, CorePortalCapabilities::VOLUNTEER_USE)->allowed
            && $authz->decideForPerson($personId, CorePortalCapabilities::CALENDAR_VIEW)->allowed;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function events(int $personId, DateTimeImmutable $from, DateTimeImmutable $to, string $uidHost, string $scheduleUrl): array
    {
        $assignments = VolunteerAssignmentQuery::create()
            ->filterByPersonId($personId)
            ->filterByStatus(self::SHOWN_STATUSES, Criteria::IN)
            ->useOccurrenceQuery()
                ->filterByOccurrenceDate($from->format('Y-m-d'), Criteria::GREATER_EQUAL)
                ->filterByOccurrenceDate($to->format('Y-m-d'), Criteria::LESS_EQUAL)
            ->endUse()
            ->orderById()
            ->find();

        $entries = [];
        $schedules = new VolunteerScheduleService();
        $now = new DateTimeImmutable();
        $leadMinutes = max(0, SystemConfig::getIntValue('iVolunteerReminderLeadHours')) * 60;

        foreach ($assignments as $assignment) {
            $occurrence = VolunteerOccurrenceQuery::create()->findPk((int) $assignment->getOccurrenceId());
            if (!$occurrence instanceof VolunteerOccurrence) {
                continue;
            }

            $entry = self::entry($assignment, $occurrence, $schedules, $uidHost);
            $ends = self::endOf($entry);
            $upcoming = $ends >= $now;
            $status = (string) $assignment->getStatus();
            $cancelled = $occurrence->getStatus() === VolunteerOccurrence::STATUS_CANCELLED;

            if ($cancelled) {
                if (!$upcoming || $status === VolunteerAssignment::STATUS_COMPLETED) {
                    continue;
                }
                // The title marks it rather than STATUS:CANCELLED, which some apps hide.
                $entry['title'] = sprintf(gettext('Cancelled: %s'), $entry['title']);
                $entry['transparent'] = true;
            } elseif ($status === VolunteerAssignment::STATUS_PENDING) {
                if (!$upcoming) {
                    continue;
                }
                $entry['title'] = sprintf(gettext('Asked to serve: %s'), $entry['title']);
                $entry['status'] = 'TENTATIVE';
                $entry['extendedProps']['description'] = sprintf(
                    gettext('Please accept or decline on My schedule: %s'),
                    $scheduleUrl
                );
            } else {
                $entry['title'] = sprintf(gettext('Serving: %s'), $entry['title']);
                $entry['status'] = 'CONFIRMED';
            }

            if (!$cancelled && $upcoming && $status !== VolunteerAssignment::STATUS_COMPLETED && $leadMinutes > 0) {
                $entry['alarmMinutes'] = $leadMinutes;
            }

            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * @return array<string, mixed>
     */
    private static function entry(
        VolunteerAssignment $assignment,
        VolunteerOccurrence $occurrence,
        VolunteerScheduleService $schedules,
        string $uidHost
    ): array {
        $window = $schedules->resolveOccurrenceWindow($occurrence);
        $schedule = VolunteerScheduleQuery::create()->findPk((int) $occurrence->getScheduleId());
        $team = $schedule === null || $schedule->getTeamId() === null
            ? null
            : VolunteerTeamQuery::create()->findPk((int) $schedule->getTeamId());
        $position = VolunteerPositionQuery::create()->findPk((int) $assignment->getPositionId());
        $event = $occurrence->getEventId() === null ? null : EventQuery::create()->findPk((int) $occurrence->getEventId());

        $positionName = $position === null ? gettext('Volunteer') : (string) $position->getName();
        $title = $team === null ? $positionName : sprintf('%s (%s)', $positionName, (string) $team->getName());

        $timed = $window['start'] !== null && $window['end'] !== null;

        return [
            'uid' => 'volunteer-assignment-' . (int) $assignment->getId() . '@' . $uidHost,
            'title' => $title,
            'allDay' => !$timed,
            'start' => $timed ? $window['start']->format(DateTimeInterface::ATOM) : $occurrence->getOccurrenceDate('Y-m-d'),
            'end' => $timed ? $window['end']->format(DateTimeInterface::ATOM) : null,
            'extendedProps' => [
                'location' => $event === null ? '' : $event->getFeedLocation(),
            ],
        ];
    }

    /**
     * When an entry is over: its end, or the end of its day for a whole-day one.
     *
     * @param array<string, mixed> $entry
     */
    private static function endOf(array $entry): DateTimeImmutable
    {
        if ($entry['allDay']) {
            return (new DateTimeImmutable((string) $entry['start']))->setTime(23, 59, 59);
        }

        return new DateTimeImmutable((string) $entry['end']);
    }
}
