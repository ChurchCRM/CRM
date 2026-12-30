<?php

namespace ChurchCRM\dto;

use ChurchCRM\model\ChurchCRM\Calendar;
use ChurchCRM\model\ChurchCRM\Event;

class FullCalendarEvent
{
    //the properties of this DTO are designed to align with the JSON object
    //expected by FullCalendar JS: https://fullcalendar.io/docs/event_data/Event_Object/

    public string $title;
    public string $start; // date-string
    public ?string $color = null;
    public ?string $contrastColor = null;
    public ?string $end = null; // date-string
    public bool $allDay;
    public ?string $url = null;
    public string $id;
    public bool $editable;
    /** @var array<string,mixed>|null Extra metadata passed through to FullCalendar extendedProps */
    public ?array $extendedProps = null;

    /**
     * @param array{gapCount: int, liveCount: int, requiredCount: int, staffed: bool, occurrenceIds: int[]}|null $volunteerStaffing
     *     Volunteer v2 staffing roll-up for this event (#9713, design §3.5), or null when the
     *     event has no V2 occurrence the caller may see. Passed in rather than derived here:
     *     the caller resolves it for the whole feed in one call
     *     (`VolunteerAssignmentService::getEventStaffingSummary()`), because deriving it per
     *     event would fan a month of calendar out into one query per row — and because that
     *     is also where the per-caller scoping lives.
     * @param bool $publicFeed true for a feed anyone with the calendar token can read
     */
    public static function createFromEvent(Event $CRMEvent, Calendar $CRMCalendar, ?array $volunteerStaffing = null, bool $publicFeed = false): self
    {
        $fce = new self();

        $fce->title = $CRMEvent->getTitle();
        // Match the event form's church-local midnight convention.
        $endTime = $CRMEvent->getEnd('H:i');
        $fce->allDay = $endTime === null || ($CRMEvent->getStart('H:i') === '00:00' && $endTime === '00:00');

        if ($fce->allDay) {
            $fce->start = $CRMEvent->getStart('Y-m-d');
            $endDate = $CRMEvent->getEnd('Y-m-d');
            // FullCalendar defaults to one day. A later end marks the first day outside the event.
            $fce->end = $endDate !== null && $endDate > $fce->start ? $endDate : null;
        } else {
            $fce->start = $CRMEvent->getStart('c');
            $fce->end = $CRMEvent->getEnd('c');
        }

        $fce->id = $CRMEvent->getId();
        $fce->color = '#' . $CRMCalendar->getBackgroundColor();
        $fce->contrastColor = '#' . $CRMCalendar->getForegroundColor();
        $fce->editable = $CRMEvent->isEditable();

        // Clicking an event someone may edit opens the editor, where its link shows.
        // A public feed never carries the link.
        $url = $CRMEvent->getURL();
        if ($url && !$fce->editable && !$publicFeed) {
            $fce->url = $url;
        }

        // Identity of the calendar this copy was loaded from. The staff calendar
        // fetches one feed per calendar, so an event pinned to two calendars
        // arrives twice; the client collapses those copies and uses this to
        // show both calendars on the one chip that remains.
        $extendedProps = [
            'calendarId' => (int) $CRMCalendar->getId(),
            'calendarName' => (string) $CRMCalendar->getName(),
            'calendarColor' => '#' . $CRMCalendar->getBackgroundColor(),
        ];

        $location = $publicFeed ? $CRMEvent->getFeedLocation() : $CRMEvent->getPlaceLabel();
        if ($location !== '') {
            $extendedProps['location'] = $location;
        }

        $desc = $CRMEvent->getDesc();
        if ($desc) {
            $extendedProps['description'] = strip_tags($desc);
        }

        try {
            $country = $CRMEvent->getVirtualColumn('holidayCountry');
            $type    = $CRMEvent->getVirtualColumn('holidayType');
            if ($country !== null) {
                $extendedProps['country'] = $country;
            }
            if ($type !== null) {
                $extendedProps['type'] = $type;
            }
        } catch (\Throwable) {
            // not a holiday event — virtual columns absent
        }

        // Volunteer v2 staffing (#9713, §3.5). Only set when the caller may actually see
        // this event's staffing: an event with no visible V2 occurrence keeps exactly the
        // extendedProps it had before, so nothing downstream has to special-case a zero.
        if ($volunteerStaffing !== null) {
            $extendedProps['volunteerGapCount'] = (int) $volunteerStaffing['gapCount'];
            $extendedProps['volunteerStaffed'] = (bool) $volunteerStaffing['staffed'];
        }

        $fce->extendedProps = $extendedProps;

        return $fce;
    }
}
