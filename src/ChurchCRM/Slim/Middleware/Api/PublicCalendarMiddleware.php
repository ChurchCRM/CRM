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
use Propel\Runtime\ActiveQuery\Criteria;

use Laminas\Diactoros\Response;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\Views\PhpRenderer;

class PublicCalendarMiddleware implements MiddlewareInterface
{
    // Applied only when the caller omits the matching query param, so a
    // parameter-free request against a long-lived calendar stays bounded
    // instead of loading its entire event history.
    private const DEFAULT_WINDOW_DAYS_BEFORE = 90;
    private const DEFAULT_WINDOW_DAYS_AFTER = 365;
    private const DEFAULT_MAX_EVENTS = 500;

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
        } else {
            $start_date = new DateTime('now', $churchTz);
            $start_date->setTime(0, 0, 0);
            $start_date->modify('-' . self::DEFAULT_WINDOW_DAYS_BEFORE . ' days');
        }

        $end_date = null;
        if (isset($params['end'])) {
            $end_date = DateTime::createFromFormat(DateTime::ATOM, $params['end'])
                ?: DateTime::createFromFormat('Y-m-d\TH:i:s', $params['end'], $churchTz)
                ?: DateTime::createFromFormat('Y-m-d', $params['end'], $churchTz);
            if ($end_date === false || $end_date === null) {
                return null;
            }
        } else {
            $end_date = new DateTime('now', $churchTz);
            $end_date->modify('+' . self::DEFAULT_WINDOW_DAYS_AFTER . ' days');
        }

        $events = EventQuery::create()
            ->joinCalendarEvent()
            ->useCalendarEventQuery()
            ->filterByCalendar($calendar)
            ->endUse()
            ->orderBy(EventTableMap::COL_EVENT_START);

        // Keep events that overlap the view: event ends after view starts, or has no end (all-day/open).
        // $start_date and $end_date are never null here — either the caller's own start/end, or the
        // default window applied above when the caller passed none.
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

        // Keep events that start before the view ends
        $events->filterByStart($end_date, Criteria::LESS_THAN);

        $max_events = \array_key_exists('max', $params)
            ? InputUtils::filterInt($params['max'])
            : self::DEFAULT_MAX_EVENTS;
        $events->limit($max_events);

        return $events->find();
    }
}
