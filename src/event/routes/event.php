<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\Cart;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\EventQuery;
use ChurchCRM\model\ChurchCRM\EventTypeQuery;
use ChurchCRM\Service\FlashService;
use ChurchCRM\Slim\Middleware\Request\Auth\AddEventsRoleAuthMiddleware;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;

// GET /event/cart-to-event — display the cart-to-event assignment page
$app->get('/cart-to-event', function (Request $request, Response $response): Response {
    AuthenticationManager::redirectHomeIfFalse(
        AuthenticationManager::getCurrentUser()->isManageGroupsEnabled(),
        'ManageGroups'
    );

    $selectedEventType = 0;
    $params = $request->getQueryParams();
    if (isset($params['typeId'])) {
        $selectedEventType = (int) $params['typeId'];
    }

    $eventQuery = EventQuery::create();
    if ($selectedEventType > 0) {
        $eventType = EventTypeQuery::create()->findOneById($selectedEventType);
        if ($eventType) {
            $eventQuery->filterByEventType($eventType);
        }
    }

    $aPeopleInCart = [];
    $cartCount = 0;
    if (Cart::hasPeople()) {
        $aPeopleInCart = Cart::getCartPeople();
        $cartCount = count($aPeopleInCart);
    }

    $flash = FlashService::take();

    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    return $renderer->render($response, 'cart-to-event.php', [
        'sRootPath'         => SystemURLs::getRootPath(),
        'sPageTitle'        => gettext('Add Cart to Event'),
        'sPageSubtitle'     => gettext('Assign cart items to an event'),
        'aBreadcrumbs'      => PageHeader::breadcrumbs([
            [gettext('Events'), '/event/dashboard'],
            [gettext('Add Cart to Event')],
        ]),
        'aPeopleInCart'     => $aPeopleInCart,
        'cartCount'         => $cartCount,
        'aEvents'           => $eventQuery->find(),
        'aEventTypes'       => EventTypeQuery::create()->find(),
        'selectedEventType' => $selectedEventType,
        'sGlobalMessage'      => $flash['message'] ?? '',
        'sGlobalMessageClass' => $flash['class'] ?? 'success',
    ]);
})->add(new AddEventsRoleAuthMiddleware());

// POST /event/cart-to-event — process the form submission. Requires AddEvent + ManageGroups.
$app->post('/cart-to-event', function (Request $request, Response $response) {
    AuthenticationManager::redirectHomeIfFalse(
        AuthenticationManager::getCurrentUser()->isManageGroupsEnabled(),
        'ManageGroups'
    );

    $body = $request->getParsedBody();
    $iEventID = (int) ($body['eventId'] ?? 0);
    $backUrl = SystemURLs::getRootPath() . '/event/cart-to-event';
    $typeId = (int) ($body['typeId'] ?? 0);
    if ($typeId > 0) {
        $backUrl .= '?typeId=' . $typeId;
    }
    $redirectBack = function (string $message) use ($response, $backUrl) {
        FlashService::set($message, 'danger');

        return $response->withHeader('Location', $backUrl)->withStatus(302);
    };

    if (!Cart::hasPeople()) {
        return $redirectBack(gettext('Your cart is empty'));
    }

    $event = $iEventID > 0 ? EventQuery::create()->findPk($iEventID) : null;
    if ($event === null) {
        return $redirectBack(gettext('Select an event to check the cart in to.'));
    }

    $iCount = 0;
    $iFailed = 0;
    foreach (Cart::getPersonIds() as $personId) {
        try {
            $event->checkInPerson((int) $personId);
            Cart::removePerson($personId);
            $iCount++;
        } catch (\Throwable $ex) {
            $iFailed++;
            LoggerUtils::getAppLogger()->error('An error occurred when saving event attendance', ['exception' => $ex]);
        }
    }

    if ($iFailed > 0) {
        return $redirectBack(sprintf(
            gettext('%1$d checked in, %2$d could not be checked in and remain in the cart. See the application log for details.'),
            $iCount,
            $iFailed
        ));
    }

    return $response
        ->withHeader('Location', SystemURLs::getRootPath() . '/event/checkin/' . $iEventID . '?addedCount=' . $iCount)
        ->withStatus(302);
})->add(new AddEventsRoleAuthMiddleware());
