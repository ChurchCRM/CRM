<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\CalendarQuery;
use ChurchCRM\model\ChurchCRM\EventTypeQuery;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\Service\EventService;
use ChurchCRM\Service\FlashService;
use ChurchCRM\Service\LocationService;
use ChurchCRM\Service\RecurrenceDateGenerator;
use ChurchCRM\Slim\Middleware\Request\Auth\AddEventsRoleAuthMiddleware;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;

// GET /event/repeat-editor — display the repeat event creation form
$app->get('/repeat-editor[/{typeId}]', function (Request $request, Response $response, array $args): Response {
    $params = $request->getQueryParams();
    $typeId = (int) ($args['typeId'] ?? $params['typeId'] ?? 0);

    $eventType = null;
    $typeName = '';
    $defStartTime = '09:00';
    $defEndTime = '10:00';
    $defRecurType = 'weekly';
    $defRecurDOW = 'Sunday';
    $defRecurDOM = 1;
    $defRecurDOY = '01-01';

    if ($typeId > 0) {
        $eventType = EventTypeQuery::create()->findOneById($typeId);
        if ($eventType !== null) {
            $typeName = $eventType->getName();
            $defStart = $eventType->getDefStartTime();
            if ($defStart instanceof \DateTime) {
                $defStartTime = $defStart->format('H:i');
                $endHour = ((int) $defStart->format('H') + 1) % 24;
                $defEndTime = sprintf('%02d:%s', $endHour, $defStart->format('i'));
            } elseif (!empty($defStart)) {
                $dt = \DateTime::createFromFormat('H:i:s', (string) $defStart) ?: \DateTime::createFromFormat('H:i', (string) $defStart);
                if ($dt) {
                    $defStartTime = $dt->format('H:i');
                    $endHour = ((int) $dt->format('H') + 1) % 24;
                    $defEndTime = sprintf('%02d:%s', $endHour, $dt->format('i'));
                }
            }
            $defRecurType = $eventType->getDefRecurType() ?: 'weekly';
            $defRecurDOW = $eventType->getDefRecurDow() ?: 'Sunday';
            $rawDOM = $eventType->getDefRecurDom();
            $defRecurDOM = ($rawDOM !== null && $rawDOM !== '') ? (int) $rawDOM : 1;
            $defDOY = $eventType->getDefRecurDoy();
            if ($defDOY instanceof \DateTime) {
                $defRecurDOY = $defDOY->format('m-d');
            } elseif (!empty($defDOY)) {
                $parts = explode('-', (string) $defDOY);
                if (count($parts) >= 3) {
                    $defRecurDOY = $parts[1] . '-' . $parts[2];
                } elseif (count($parts) === 2) {
                    $defRecurDOY = (string) $defDOY;
                }
            }
        }
    }

    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    return $renderer->render($response, 'repeat-editor.php', [
        'sRootPath'       => SystemURLs::getRootPath(),
        'sPageTitle'      => gettext('Create Repeat Events'),
        'sPageSubtitle'   => gettext('Bulk-create a series of recurring events'),
        'aBreadcrumbs'    => PageHeader::breadcrumbs([
            [gettext('Events'), '/event/dashboard'],
            [gettext('Create Repeat Events')],
        ]),
        'typeId'          => $typeId,
        'eventType'       => $eventType,
        'typeName'        => $typeName,
        'defStartTime'    => $defStartTime,
        'defEndTime'      => $defEndTime,
        'defRecurType'    => $defRecurType,
        'defRecurDOW'     => $defRecurDOW,
        'defRecurDOM'     => $defRecurDOM,
        'defRecurDOY'     => $defRecurDOY,
        'allEventTypes'   => EventTypeQuery::create()->orderByName()->find(),
        'allCalendars'    => CalendarQuery::create()->orderByName()->find(),
        'allGroups'       => GroupQuery::create()->orderByName()->find(),
        'places'          => (new LocationService())->pickerList(),
        'rangeStart'      => DateTimeUtils::getTodayDate(),
        'rangeEnd'        => (new \DateTime('+1 year'))->format('Y-m-d'),
    ]);
})->add(new AddEventsRoleAuthMiddleware());

// POST /event/repeat-editor — process repeat event creation. Requires AddEvent permission.
$app->post('/repeat-editor', function (Request $request, Response $response) {
    $body = $request->getParsedBody();

    $iTypeID      = InputUtils::filterInt($body['typeId'] ?? 0);
    $sTitle       = InputUtils::sanitizeText($body['EventTitle'] ?? '');
    $sDesc        = InputUtils::sanitizeHTML($body['EventDescInput'] ?? '');
    $sText        = InputUtils::sanitizeHTML($body['EventTextInput'] ?? '');
    $sStartTime   = InputUtils::sanitizeText($body['StartTime'] ?? '09:00');
    $sEndTime     = InputUtils::sanitizeText($body['EndTime'] ?? '10:00');
    $sRecurType   = InputUtils::sanitizeText($body['RecurType'] ?? '');
    $sRecurDOW    = InputUtils::sanitizeText($body['RecurDOW'] ?? 'Sunday');
    $iRecurDOM    = InputUtils::filterInt($body['RecurDOM'] ?? 1);
    $sRecurDOY    = InputUtils::sanitizeText($body['RecurDOY'] ?? '01-01');
    $iRecurWOM    = InputUtils::filterInt($body['RecurWOM'] ?? 0);
    $sRangeStart  = InputUtils::sanitizeText($body['RangeStart'] ?? '');
    $sRangeEnd    = InputUtils::sanitizeText($body['RangeEnd'] ?? '');
    $iLinkedGroup = InputUtils::filterInt($body['LinkedGroupId'] ?? 0);
    $pinnedCalendars = [];
    if (!empty($body['PinnedCalendars'])) {
        foreach ((array) $body['PinnedCalendars'] as $calId) {
            $pinnedCalendars[] = (int) $calId;
        }
    }

    $errorMsg = '';

    // Strict YYYY-MM-DD validation — comparing two arbitrary strings with > can
    // produce wrong results, and an unparseable date would later throw inside
    // EventService::createRepeatEvents() (caught as InvalidArgumentException
    // there now, but better to validate up front and give a clear error here).
    $startIso = DateTimeUtils::parseIsoDate($sRangeStart);
    $endIso = DateTimeUtils::parseIsoDate($sRangeEnd);

    if (empty($iTypeID)) {
        $errorMsg = gettext('You must select an event type.');
    } elseif (empty($sTitle)) {
        $errorMsg = gettext('Event title is required.');
    } elseif (!in_array($sRecurType, RecurrenceDateGenerator::SUPPORTED_RECUR_TYPES, true)) {
        $errorMsg = gettext('You must select a valid recurrence pattern.');
    } elseif (empty($sRangeStart) || empty($sRangeEnd)) {
        $errorMsg = gettext('You must specify a date range.');
    } elseif ($startIso === '') {
        $errorMsg = gettext('Range start must be a valid YYYY-MM-DD date.');
    } elseif ($endIso === '') {
        $errorMsg = gettext('Range end must be a valid YYYY-MM-DD date.');
    } elseif ($startIso > $endIso) {
        $errorMsg = gettext('Range start must be before range end.');
    }

    if (!empty($errorMsg)) {
        FlashService::set($errorMsg, 'danger');
        $target = SystemURLs::getRootPath() . '/event/repeat-editor';
        if ($iTypeID > 0) {
            $target .= '/' . $iTypeID;
        }

        return $response->withHeader('Location', $target)->withStatus(302);
    }

    try {
        $service = new EventService();
        $createdIds = $service->createRepeatEvents([
            'title'           => $sTitle,
            'typeId'          => $iTypeID,
            'desc'            => $sDesc,
            'text'            => $sText,
            'startTime'       => $sStartTime,
            'endTime'         => $sEndTime,
            'recurType'       => $sRecurType,
            'recurDOW'        => $sRecurDOW,
            'recurDOM'        => $iRecurDOM,
            'recurDOY'        => $sRecurDOY,
            'recurWOM'        => $iRecurWOM,
            'rangeStart'      => $sRangeStart,
            'rangeEnd'        => $sRangeEnd,
            'pinnedCalendars' => $pinnedCalendars,
            'linkedGroupId'   => $iLinkedGroup,
            'place'           => $service->placeFields([
                'LocationId' => $body['LocationId'] ?? 0,
                'Room' => InputUtils::sanitizeText($body['Room'] ?? ''),
            ]),
            'inactive'        => InputUtils::filterInt($body['EventStatus'] ?? 0),
        ]);
        $count = count($createdIds);
        FlashService::set(sprintf(
            ngettext('%d repeat event created successfully.', '%d repeat events created successfully.', $count),
            $count
        ));
    } catch (\InvalidArgumentException $e) {
        FlashService::set($e->getMessage(), 'danger');
    } catch (\Throwable $e) {
        LoggerUtils::getAppLogger()->error('Repeat event creation failed', ['exception' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
        FlashService::set(gettext('Repeat events could not be created. Check the application log for details.'), 'danger');
    }

    return $response
        ->withHeader('Location', SystemURLs::getRootPath() . '/event/dashboard')
        ->withStatus(302);
})->add(new AddEventsRoleAuthMiddleware());
