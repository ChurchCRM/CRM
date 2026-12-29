<?php

namespace ChurchCRM\Slim\Middleware\Api;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Calendar;
use ChurchCRM\model\ChurchCRM\CalendarQuery;
use ChurchCRM\model\ChurchCRM\EventQuery;
use ChurchCRM\model\ChurchCRM\Map\EventTableMap;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;
use DateTime;
use DateTimeImmutable;
use Propel\Runtime\ActiveQuery\Criteria;

use Laminas\Diactoros\Response;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\Routing\RouteContext;
use Slim\Views\PhpRenderer;

class PublicCalendarMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = new Response();

        if (!SystemConfig::getBooleanValue('bEnableExternalCalendarAPI')) {
            return $this->renderError(
                $request,
                $response,
                403,
                gettext('External calendar sharing is disabled'),
                gettext('The church administrator has not enabled external calendar sharing. Please contact them if you believe this is in error.'),
                'fa-lock',
            );
        }

        $CAT = SlimUtils::getRouteArgument($request, 'CalendarAccessToken');
        if (empty(trim($CAT))) {
            return $this->renderError(
                $request,
                $response,
                400,
                gettext('Missing calendar access token'),
                gettext('The calendar link is incomplete. Please check the URL with the person who sent it to you.'),
                'fa-link-slash',
            );
        }

        $calendar = CalendarQuery::create()
            ->filterByAccessToken($CAT)
            ->findOne();
        if (empty($calendar)) {
            return $this->renderError(
                $request,
                $response,
                404,
                gettext('Calendar not found'),
                gettext('This calendar link is invalid or has been revoked. Ask the church for a current link.'),
                'fa-calendar-xmark',
            );
        }

        $request = $request->withAttribute('calendar', $calendar);
        $events = $this->getEvents($request, $calendar);
        if ($events === null) {
            return $this->renderError(
                $request,
                $response,
                400,
                gettext('Invalid date format'),
                gettext('The start or end date in the link could not be understood. Try the base calendar link without date parameters.'),
                'fa-circle-question',
            );
        }
        $request = $request->withAttribute('events', $events);

        return $handler->handle($request);
    }

    /**
     * Render an error for the public calendar flow. JSON routes
     * (`/api/public/calendar/...`) get a JSON body; the browser-facing
     * HTML route (`/external/calendars/...`) gets a friendly HTML page
     * rendered with the unauthenticated header so the user sees the
     * church branding and a plain explanation instead of a raw status code.
     */
    private function renderError(
        ServerRequestInterface $request,
        ResponseInterface $response,
        int $status,
        string $title,
        string $message,
        string $icon = 'fa-calendar-xmark',
    ): ResponseInterface {
        if ($this->prefersJson($request)) {
            return SlimUtils::renderJSON(
                $response,
                ['error' => $title, 'message' => $message],
                $status,
            );
        }

        $renderer = new PhpRenderer(SystemURLs::getDocumentRoot() . '/external/templates/calendar/');

        return $renderer->render(
            $response->withStatus($status),
            'error.php',
            ['title' => $title, 'message' => $message, 'icon' => $icon],
        );
    }

    /**
     * JSON for the `/api/public/calendar/...` endpoints (machine clients
     * and the embedded FullCalendar fetch), HTML for everything else.
     * Falls back to JSON if the client explicitly asks for it via Accept.
     */
    private function prefersJson(ServerRequestInterface $request): bool
    {
        $path = $request->getUri()->getPath();
        if (str_contains($path, '/api/')) {
            return true;
        }
        $accept = strtolower($request->getHeaderLine('Accept'));
        if ($accept !== '' && str_contains($accept, 'application/json') && !str_contains($accept, 'text/html')) {
            return true;
        }

        return false;
    }

    /**
     * Slim matches routes on the decoded path, so the matched route (not the raw
     * request URI) decides whether feed bounds apply.
     */
    private function isFeedRoute(ServerRequestInterface $request): bool
    {
        $route = RouteContext::fromRequest($request)->getRoute();
        if ($route === null) {
            return false;
        }

        return preg_match('#/calendar/\{CalendarAccessToken\}/(events|ics)$#', $route->getPattern()) === 1;
    }

    private function getEvents(ServerRequestInterface $request, Calendar $calendar): mixed
    {
        $params = $request->getQueryParams();

        // Note: FullCalendar also sends a `timeZone` query param when using a named timezone.
        // We intentionally ignore it — all dates are stored and served in the church timezone
        // (sTimeZone / DateTimeUtils::getConfiguredTimezone()), which is what we told FullCalendar
        // to use in the first place. Reading it from the client would open a spoofing vector.

        // Uses ?: (not ??) because DateTime::createFromFormat() returns false (not null) on failure.
        // ATOM format includes timezone in the string (P specifier), so $churchTz is only needed
        // for the fallback formats where FullCalendar omits the offset.
        $churchTz = DateTimeUtils::getConfiguredTimezone();

        $start_date = null;
        if (isset($params['start'])) {
            $start_date = DateTime::createFromFormat(DateTime::ATOM, $params['start'])
                ?: DateTime::createFromFormat('Y-m-d\TH:i:s', $params['start'], $churchTz)
                ?: DateTime::createFromFormat('Y-m-d', $params['start'], $churchTz);
            if ($start_date === false || $start_date === null) {
                return null;
            }
            $start_date->setTime(0, 0, 0);
        }

        $end_date = null;
        if (isset($params['end'])) {
            $end_date = DateTime::createFromFormat(DateTime::ATOM, $params['end'])
                ?: DateTime::createFromFormat('Y-m-d\TH:i:s', $params['end'], $churchTz)
                ?: DateTime::createFromFormat('Y-m-d', $params['end'], $churchTz);
            if ($end_date === false || $end_date === null) {
                return null;
            }
        }

        // Parameter-free requests on the /events and /ics feed routes use the
        // configured feed defaults. A setting of 0 means unbounded, so an
        // install that never touches the settings keeps the pre-settings
        // behavior: the full calendar, no window, no cap. The /fullcalendar
        // route and the external HTML page share this middleware but never
        // get the feed defaults — the embedded calendar must keep showing the
        // full, unfiltered calendar even when an administrator sets bounds.
        // Date-only and max-only requests keep the behavior they had before
        // these settings existed.
        $is_feed_route = $this->isFeedRoute($request);
        $apply_feed_defaults = $is_feed_route && !isset($params['start']) && !isset($params['end']) && !isset($params['max']);
        if ($apply_feed_defaults) {
            $months_back = max(0, SystemConfig::getIntValue('iCalendarFeedMonthsBack'));
            $months_ahead = max(0, SystemConfig::getIntValue('iCalendarFeedMonthsAhead'));
            if ($months_back > 0) {
                $start_date = DateTimeUtils::addMonthsClamped(new DateTimeImmutable('now', $churchTz), -$months_back)->setTime(0, 0, 0);
            }
            if ($months_ahead > 0) {
                $end_date = DateTimeUtils::addMonthsClamped(new DateTimeImmutable('now', $churchTz), $months_ahead)->setTime(23, 59, 59);
            }
        }

        $events = EventQuery::create()
            ->joinCalendarEvent()
            ->useCalendarEventQuery()
            ->filterByCalendar($calendar)
            ->endUse()
            ->orderBy(EventTableMap::COL_EVENT_START);

        if ($start_date !== null) {
            // Keep events that overlap the view: event ends after view starts, or has no end (all-day/open).
            //
            // This MUST be built with condition()/combine() rather than a raw
            // where('... IS NULL OR ... >= ?'). Propel ANDs every criterion onto the WHERE
            // clause verbatim, without wrapping it in parentheses, so a raw top-level OR
            // escapes the calendar filter above (`cal AND end IS NULL OR end >= ?` — OR binds
            // looser than AND) and the query returns every calendar's events. Combined
            // criteria, by contrast, are parenthesised when the statement is built.
            $events->condition('noEnd', EventTableMap::COL_EVENT_END . ' IS NULL');
            $events->condition('endsAfterViewStart', EventTableMap::COL_EVENT_END . ' >= ?', $start_date->format('Y-m-d H:i:s'));
            $events->combine(['noEnd', 'endsAfterViewStart'], 'or', 'overlapsView');
            $events->where(['overlapsView']);
        }

        if ($end_date !== null) {
            // Keep events that start before the view ends
            $events->filterByStart($end_date, Criteria::LESS_THAN);
        }

        if (\array_key_exists('max', $params)) {
            $max_events = InputUtils::filterInt($params['max']);
            $events->limit($max_events);
        } elseif ($apply_feed_defaults) {
            // Parameter-free requests are capped by the configured feed
            // default; 0 (the shipped default) leaves the feed uncapped.
            $max_events = max(0, SystemConfig::getIntValue('iCalendarFeedMaxEvents'));
            if ($max_events > 0) {
                $events->limit($max_events);
            }
        }

        return $events->find();
    }
}
