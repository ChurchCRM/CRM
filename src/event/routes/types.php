<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\EventCountName;
use ChurchCRM\model\ChurchCRM\EventCountNameQuery;
use ChurchCRM\model\ChurchCRM\EventQuery;
use ChurchCRM\model\ChurchCRM\EventType;
use ChurchCRM\model\ChurchCRM\EventTypeQuery;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\Service\FlashService;
use ChurchCRM\Slim\Middleware\Request\Auth\AddEventsRoleAuthMiddleware;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;

// GET /event/types — list all event types
$app->get('/types', function (Request $request, Response $response): Response {
    $eventTypes = EventTypeQuery::create()->orderById()->find();
    $rows = [];

    foreach ($eventTypes as $et) {
        $startTime = $et->getDefStartTime();
        if ($startTime instanceof \DateTime) {
            $displayTime = DateTimeUtils::formatDisplayTime($startTime);
        } elseif (is_string($startTime) && $startTime !== '') {
            $dt = \DateTime::createFromFormat('H:i:s', $startTime);
            $displayTime = $dt ? DateTimeUtils::formatDisplayTime($dt) : $startTime;
        } else {
            $displayTime = '';
        }

        $recurType = $et->getDefRecurType();
        switch ($recurType) {
            case 'weekly':
                $recurText = gettext('Weekly on') . ' ' . gettext($et->getDefRecurDOW() . 's');
                break;
            case 'monthly':
                $recurText = gettext('Monthly on') . ' ' . date('jS', mktime(0, 0, 0, 1, (int) $et->getDefRecurDOM(), 2000));
                break;
            case 'yearly':
                $doy = $et->getDefRecurDOY('Y-m-d');
                $recurText = gettext('Yearly on') . ' ' . mb_substr((string) $doy, 5);
                break;
            default:
                $recurText = gettext('None');
        }

        // Count names
        $countNames = EventCountNameQuery::create()
            ->filterByTypeId((int) $et->getId())
            ->orderById()
            ->find();

        $countList = [];
        foreach ($countNames as $cn) {
            $countList[] = $cn->getName();
        }

        $eventUsageCount = EventQuery::create()->filterByType((int) $et->getId())->count();

        $rows[] = [
            'id'         => (int) $et->getId(),
            'name'       => $et->getName(),
            'recurText'  => $recurText,
            'startTime'  => $displayTime,
            'countList'  => implode(', ', $countList),
            'active'     => (int) $et->getActive(),
            'eventCount' => $eventUsageCount,
        ];
    }

    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    return $renderer->render($response, 'types-list.php', [
        'sRootPath'      => SystemURLs::getRootPath(),
        'sPageTitle'     => gettext('Event Types'),
        'sPageSubtitle'  => gettext('Manage event names, recurrence patterns, and attendance counts'),
        'aBreadcrumbs'   => PageHeader::breadcrumbs([
            [gettext('Events'), '/event/dashboard'],
            [gettext('Event Types')],
        ]),
        'sPageHeaderButtons' => PageHeader::buttons([
            ['label' => gettext('Add Event Type'), 'url' => '/event/types/new', 'icon' => 'fa-plus', 'adminOnly' => false],
        ]),
        'rows' => $rows,
    ]);
})->add(new AddEventsRoleAuthMiddleware());

// GET /event/types/new — create new event type form
$app->get('/types/new', function (Request $request, Response $response): Response {
    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    return $renderer->render($response, 'types-new.php', [
        'sRootPath'     => SystemURLs::getRootPath(),
        'sPageTitle'    => gettext('Add New Event Type'),
        'sPageSubtitle' => gettext('Create a new event type with recurrence and attendance settings'),
        'aBreadcrumbs'  => PageHeader::breadcrumbs([
            [gettext('Events'), '/event/dashboard'],
            [gettext('Event Types'), '/event/types'],
            [gettext('New')],
        ]),
    ]);
})->add(new AddEventsRoleAuthMiddleware());

// POST /event/types/new — create new event type
$app->post('/types/new', function (Request $request, Response $response) {
    $body = $request->getParsedBody();

    $eName = InputUtils::sanitizeText($body['newEvtName'] ?? '');
    if (empty($eName)) {
        return $response->withHeader('Location', SystemURLs::getRootPath() . '/event/types/new')->withStatus(302);
    }

    $eTime = $body['newEvtStartTime'] ?? '';
    if (!empty($eTime)) {
        $dt = \DateTime::createFromFormat('g:i A', $eTime);
        if ($dt) {
            $eTime = $dt->format('H:i:s');
        }
    }

    $eRecur = InputUtils::sanitizeText($body['newEvtTypeRecur'] ?? '');
    $eDOW = InputUtils::sanitizeText($body['newEvtRecurDOW'] ?? '');
    $eDOM = InputUtils::sanitizeText($body['newEvtRecurDOM'] ?? '');
    $eDOY = InputUtils::sanitizeText($body['newEvtRecurDOY'] ?? '');
    $eCntLst = $body['newEvtTypeCntLst'] ?? '';
    $eCntArray = array_filter(array_map(trim(...), explode(',', $eCntLst)));

    $eventType = new EventType();
    $eventType->setName($eName);
    if (!empty($eTime)) {
        $eventType->setDefStartTime($eTime);
    }
    if (!empty($eRecur)) {
        $eventType->setDefRecurType($eRecur);
    }
    if (!empty($eDOW)) {
        $dayOfWeekMap = ['1' => 'Sunday', '2' => 'Monday', '3' => 'Tuesday', '4' => 'Wednesday', '5' => 'Thursday', '6' => 'Friday', '7' => 'Saturday'];
        if (isset($dayOfWeekMap[$eDOW])) {
            $eDOW = $dayOfWeekMap[$eDOW];
        }
        $eventType->setDefRecurDOW($eDOW);
    }
    if (!empty($eDOM)) {
        $eventType->setDefRecurDOM($eDOM);
    }
    if (!empty($eDOY)) {
        $eventType->setDefRecurDOY($eDOY);
    }
    $eventType->setActive(1);
    $eventType->save();

    $newId = (int) $eventType->getId();

    foreach ($eCntArray as $cCnt) {
        $existing = EventCountNameQuery::create()
            ->filterByTypeId($newId)
            ->filterByName($cCnt)
            ->findOne();
        if ($existing === null) {
            $countName = new EventCountName();
            $countName->setTypeId($newId);
            $countName->setName($cCnt);
            $countName->save();
        }
    }

    return $response->withHeader('Location', SystemURLs::getRootPath() . '/event/types')->withStatus(302);
})->add(new AddEventsRoleAuthMiddleware());

// GET /event/types/{id} — edit event type
$app->get('/types/{id}', function (Request $request, Response $response, array $args) {
    $tyid = (int) $args['id'];
    $eventType = EventTypeQuery::create()->findOneById($tyid);

    if ($eventType === null) {
        return $response->withHeader('Location', SystemURLs::getRootPath() . '/event/types')->withStatus(302);
    }

    $defStartTime = $eventType->getDefStartTime();
    if ($defStartTime instanceof \DateTime) {
        $startTime24h = $defStartTime->format('H:i');
    } elseif (is_string($defStartTime) && $defStartTime !== '') {
        $dt = \DateTime::createFromFormat('H:i:s', $defStartTime);
        $startTime24h = $dt ? $dt->format('H:i') : '09:00';
    } else {
        $startTime24h = '09:00';
    }
    $startTimeDisplay = DateTimeUtils::formatDisplayTime(\DateTime::createFromFormat('H:i', $startTime24h));

    $recurType = $eventType->getDefRecurType();
    switch ($recurType) {
        case 'weekly':
            $recurText = gettext('Weekly on') . ' ' . gettext($eventType->getDefRecurDOW() . 's');
            break;
        case 'monthly':
            $recurText = gettext('Monthly on') . ' ' . date('jS', mktime(0, 0, 0, 1, (int) $eventType->getDefRecurDOM(), 2000));
            break;
        case 'yearly':
            $doy = $eventType->getDefRecurDOY('Y-m-d');
            $recurText = gettext('Yearly on') . ' ' . mb_substr((string) $doy, 5);
            break;
        default:
            $recurText = gettext('None');
    }

    $counts = EventCountNameQuery::create()->filterByTypeId($tyid)->orderById()->find();
    $countsArray = [];
    foreach ($counts as $c) {
        $countsArray[] = ['id' => (int) $c->getId(), 'name' => $c->getName()];
    }

    $groups = GroupQuery::create()->orderByName()->find();

    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    $flash = FlashService::take();

    return $renderer->render($response, 'types-edit.php', [
        'sRootPath'        => SystemURLs::getRootPath(),
        'sPageTitle'       => gettext('Edit Event Type'),
        'sPageSubtitle'    => $eventType->getName(),
        'aBreadcrumbs'     => PageHeader::breadcrumbs([
            [gettext('Events'), '/event/dashboard'],
            [gettext('Event Types'), '/event/types'],
            [gettext('Edit')],
        ]),
        'eventType'        => $eventType,
        'startTimeDisplay' => $startTimeDisplay,
        'startTime24h' => $startTime24h,
        'recurText'        => $recurText,
        'counts'           => $countsArray,
        'groups'           => $groups,
        'sGlobalMessage'      => $flash['message'] ?? '',
        'sGlobalMessageClass' => $flash['class'] ?? 'success',
    ]);
})->add(new AddEventsRoleAuthMiddleware());

// POST /event/types/{id} — handle edit actions
$app->post('/types/{id}', function (Request $request, Response $response, array $args) {
    $tyid = (int) $args['id'];
    $body = $request->getParsedBody();
    $action = $body['Action'] ?? '';

    // Handle DELETE_<countId> action for removing a count
    if (str_starts_with($action, 'DELETE_')) {
        $ctid = (int) mb_substr($action, 7);
        EventCountNameQuery::create()->filterById($ctid)->delete();
        return $response->withHeader('Location', SystemURLs::getRootPath() . '/event/types/' . $tyid)->withStatus(302);
    }

    // Handle RENAME_<countId> action for renaming an existing count category
    if (str_starts_with($action, 'RENAME_')) {
        $ctid = (int) mb_substr($action, 7);
        $newName = trim(InputUtils::sanitizeText($body['countName_' . $ctid] ?? ''));
        if ($ctid > 0 && $newName !== '') {
            $count = EventCountNameQuery::create()->findOneById($ctid);
            if ($count !== null && (int) $count->getTypeId() === $tyid) {
                $count->setName($newName);
                $count->save();
            }
        }
        return $response->withHeader('Location', SystemURLs::getRootPath() . '/event/types/' . $tyid)->withStatus(302);
    }

    $eventType = EventTypeQuery::create()->findOneById($tyid);
    if ($eventType === null) {
        return $response->withHeader('Location', SystemURLs::getRootPath() . '/event/types')->withStatus(302);
    }

    switch ($action) {
        case 'ADD':
            $newCTName = InputUtils::sanitizeText($body['newCountName'] ?? '');
            if (!empty($newCTName)) {
                $eventCount = new EventCountName();
                $eventCount->setTypeId($tyid);
                $eventCount->setName($newCTName);
                $eventCount->save();
            }
            break;

        case 'NAME':
            $eName = InputUtils::sanitizeText($body['newEvtName'] ?? '');
            if (!empty($eName)) {
                $eventType->setName($eName);
                $eventType->save();
            }
            break;

        case 'TIME':
            $eTime = trim((string) ($body['newEvtStartTime'] ?? ''));
            // Accept both 24-hour ("09:00") from native <input type="time"> and
            // legacy 12-hour ("9:00 AM") for backward compatibility.
            $dt = \DateTime::createFromFormat('H:i', $eTime)
                ?: \DateTime::createFromFormat('g:i A', $eTime);
            if ($dt) {
                $eventType->setDefStartTime($dt->format('H:i:s'));
                $eventType->save();
            }
            break;

        case 'SAVE':
            $active = isset($body['type_active']) ? 1 : 0;
            $groupId = (int) ($body['type_grpid'] ?? 0);
            if ($groupId !== 0 && GroupQuery::create()->findPk($groupId) === null) {
                FlashService::set(gettext('The selected Linked Group no longer exists. Choose another group or No Group.'), 'danger');
                break;
            }
            $eventType->setActive($active);
            $eventType->setGroupId($groupId ?: null);
            $eventType->save();
            break;
    }

    return $response->withHeader('Location', SystemURLs::getRootPath() . '/event/types/' . $tyid)->withStatus(302);
})->add(new AddEventsRoleAuthMiddleware());

// POST /event/types/{id}/delete — delete event type (only if no events use it)
$app->post('/types/{id}/delete', function (Request $request, Response $response, array $args) {
    $tyid = (int) $args['id'];

    // Prevent deletion if events reference this type
    $eventCount = EventQuery::create()->filterByType($tyid)->count();
    if ($eventCount > 0) {
        FlashService::set(sprintf(
            gettext('Cannot delete this event type — %d event(s) are using it. Deactivate the type instead, or reassign the events first.'),
            $eventCount
        ), 'danger');

        return $response->withHeader('Location', SystemURLs::getRootPath() . '/event/types/' . $tyid)->withStatus(302);
    }

    EventTypeQuery::create()->filterById($tyid)->delete();
    EventCountNameQuery::create()->filterByTypeId($tyid)->delete();

    return $response->withHeader('Location', SystemURLs::getRootPath() . '/event/types')->withStatus(302);
})->add(new AddEventsRoleAuthMiddleware());
