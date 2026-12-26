<?php

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Portal\Permissions\CorePortalCapabilities;
use ChurchCRM\Portal\Permissions\RequirePortalCapability;
use ChurchCRM\Portal\PortalCalendarService;
use ChurchCRM\Portal\PortalNav;
use ChurchCRM\Portal\PortalTwig;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Twig\Markup;

// GET /portal/calendar — the church calendar a member may see (design §5.3).
//
// The page itself holds no events: FullCalendar asks
// GET /api/portal/calendar/events for the window it is showing, so paging
// through months costs one small request each and the first paint is not
// waiting on a query. What the page does carry is the legend — the calendars
// that are switched on, with their colours — because that is what tells a
// member what the colours mean before any event has loaded.
$calendarHandler = function (Request $request, Response $response): Response {
    // Ministries this member runs a team for: their own calendars are marked in the
    // legend so a team leader can find the one they read every week (design §5.3).
    $ledMinistryIds = PortalCalendarService::ledMinistryIds();

    $calendars = [];
    foreach (PortalCalendarService::listChoices() as $choice) {
        if ($choice['visible']) {
            $calendars[] = [
                // Matches `calendarType:calendarId` on every event of the feed, so the legend
                // can switch one calendar's events on and off (D27).
                'key' => $choice['type'] . ':' . $choice['id'],
                'name' => $choice['name'],
                'color' => $choice['colors']['background'],
                'isMine' => $choice['ministryId'] !== null
                    && in_array($choice['ministryId'], $ledMinistryIds, true),
            ];
        }
    }

    $calendarTheme = \ChurchCRM\Service\CalendarTheme::resolve(
        SystemConfig::getValue('sCalendarTheme'),
        SystemConfig::getValue('sCalendarColor')
    );

    return PortalTwig::render(
        $response,
        'calendar/index.html.twig',
        [
            'pageTitle' => gettext('Calendar'),
            'calendars' => $calendars,
            'hasCalendars' => $calendars !== [],
            'calendarTheme' => $calendarTheme,
            // Everything the page's bundle needs, as one JSON blob the layout
            // prints verbatim rather than a scatter of data- attributes. It is
            // Markup so autoescape leaves it alone, and it is encoded with
            // InputUtils::jsonEncodeForScript() exactly as the layout's own
            // blobs are.
            'calendarConfigJson' => new Markup(InputUtils::jsonEncodeForScript([
                'eventsUrl' => SystemURLs::getRootPath() . '/api/portal/calendar/events',
                // The church's own zone, so FullCalendar renders the stored
                // wall-clock times as the church means them no matter where
                // the member is reading from (timezone-handling.md).
                'timeZone' => DateTimeUtils::getConfiguredTimezone()->getName(),
                'theme' => $calendarTheme['theme'],
                'maxWindowDays' => PortalCalendarService::MAX_WINDOW_DAYS,
                'strictMonth' => SystemConfig::getBooleanValue('bCalendarStrictMonth'),
                'strictPrint' => SystemConfig::getBooleanValue('bCalendarStrictPrint'),
                // The Subscribe dialog talks to these three; the feed address
                // itself is never rendered into the page, because the dialog
                // fetches it only when a member opens it and it is a bearer
                // secret that has no business in the HTML of every page load.
                'subscriptionUrl' => SystemURLs::getRootPath() . '/api/portal/calendar/subscription',
                'subscriptionResetUrl' => SystemURLs::getRootPath() . '/api/portal/calendar/subscription/reset',
            ]), 'UTF-8'),
        ],
        PortalNav::CALENDAR
    );
};

// While no calendar is shared with members the page does not exist for this church:
// RequirePortalCapability answers 404, as for any address the portal does not serve.
$group->get('/calendar', $calendarHandler)->add(RequirePortalCapability::any(CorePortalCapabilities::CALENDAR_VIEW));
$group->get('/calendar/', $calendarHandler)->add(RequirePortalCapability::any(CorePortalCapabilities::CALENDAR_VIEW));
