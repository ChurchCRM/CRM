<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\Cart;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\FlashService;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\Middleware\Request\Auth\ManageGroupOrSundaySchoolRoleAuthMiddleware;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\view\PageHeader;
use ChurchCRM\Volunteer\Service\VolunteerClassLinkService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;

// GET /groups/cart/add — display the cart-to-group assignment page.
//
// Auth: ManageGroupRoleAuthMiddleware is registered globally for all
// /groups/* routes in src/groups/index.php via MvcAppFactory::create().
// It enforces isManageGroupsEnabled() and returns HTTP 403 before any
// closure runs when the user lacks the permission.
$app->get('/cart/add', function (Request $request, Response $response): Response {
    // Collect cart people.
    $aPeopleInCart = [];
    $cartCount     = 0;
    if (Cart::hasPeople()) {
        $aPeopleInCart = Cart::getCartPeople();
        $cartCount = count($aPeopleInCart);
    }

    $groupQuery = GroupQuery::create()->orderByName();
    if (!AuthenticationManager::getCurrentUser()->isManageGroupsEnabled()) {
        $groupQuery->filterByType(4);
    }
    $aGroups  = $groupQuery->find();

    // Read and clear any flash message set by a prior POST redirect
    // (e.g. empty-cart warning, group-not-found error).
    // Escape for safe interpolation into the JS string in Include/Footer.php.
    $sGlobalMessage      = '';
    $sGlobalMessageClass = 'success';
    $flash = FlashService::take();
    if ($flash !== null) {
        $sGlobalMessage      = $flash['message'];
        $sGlobalMessageClass = $flash['class'];
        $flags               = JSON_INVALID_UTF8_SUBSTITUTE;
        $sGlobalMessage      = substr(json_encode($sGlobalMessage,      $flags), 1, -1);
        $sGlobalMessageClass = substr(json_encode($sGlobalMessageClass, $flags), 1, -1);
    }

    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    return $renderer->render($response, 'cart-to-group.php', [
        'sRootPath'          => SystemURLs::getRootPath(),
        'sPageTitle'         => gettext('Add Cart to Group'),
        'sPageSubtitle'      => gettext('Assign cart members to a group'),
        'aBreadcrumbs'       => PageHeader::breadcrumbs([
            [gettext('Groups'), '/groups/dashboard'],
            [gettext('Add Cart to Group')],
        ]),
        'aPeopleInCart'      => $aPeopleInCart,
        'cartCount'          => $cartCount,
        'aGroups'            => $aGroups,
        'sGlobalMessage'     => $sGlobalMessage,
        'sGlobalMessageClass' => $sGlobalMessageClass,
        'csrfToken'          => CSRFUtils::generateToken(),
    ]);
});

// POST /groups/cart/add — process form submission.
// Guards on GroupID only (not on the submit button value) so that the
// handler works correctly regardless of how the button value is serialised
// by the browser.
//
// Auth: same ManageGroupRoleAuthMiddleware guard as the GET handler above.
$app->post('/cart/add', function (Request $request, Response $response) {
    $body     = $request->getParsedBody();
    $iGroupID = !empty($body['GroupID']) ? (int) $body['GroupID'] : 0;

    if ($iGroupID > 0 && Cart::hasPeople()) {
        // Validate group exists before emptying the cart.
        $group = GroupQuery::create()->findPk($iGroupID);
        if ($group !== null) {
            if (!AuthenticationManager::getCurrentUser()->canManageGroup($group)) {
                return ManageGroupOrSundaySchoolRoleAuthMiddleware::denyPage($response);
            }
            $iGroupRole = isset($body['GroupRole']) ? (int) $body['GroupRole'] : 0;
            $iCount     = Cart::countPeople();

            // Volunteer v2 (D23): the Teacher role of a linked class is given by a team's
            // qualifications.
            $teacherLock = VolunteerClassLinkService::findTeacherWriteConflict(
                $iGroupID,
                null,
                $iGroupRole > 0 ? $iGroupRole : (int) $group->getDefaultRole()
            );
            if ($teacherLock !== null) {
                FlashService::set($teacherLock->getMessage(), 'danger');

                return $response
                    ->withHeader('Location', SystemURLs::getRootPath() . '/groups/cart/add')
                    ->withStatus(302);
            }

            $failedPeople = Cart::emptyToGroup($iGroupID, $iGroupRole);
            $successCount = $iCount - count($failedPeople);

            if ($failedPeople !== []) {
                $message = sprintf(
                    ngettext(
                        '%d Person successfully added to selected Group.',
                        '%d People successfully added to selected Group.',
                        $successCount
                    ),
                    $successCount
                );
                $message .= ' ' . sprintf(
                    gettext('%d people could not be added and remain in your cart.'),
                    count($failedPeople)
                );
                FlashService::set($message, 'warning');

                return $response
                    ->withHeader('Location', SystemURLs::getRootPath() . '/groups/cart/add')
                    ->withStatus(302);
            }

            FlashService::set(sprintf(
                ngettext(
                    '%d Person successfully added to selected Group.',
                    '%d People successfully added to selected Group.',
                    $successCount
                ),
                $successCount
            ));

            return $response
                ->withHeader('Location', SystemURLs::getRootPath() . '/groups/view/' . $iGroupID)
                ->withStatus(302);
        }
    }

    // Fall back — redirect to the form with a contextual error message.
    if ($iGroupID > 0) {
        if (!Cart::hasPeople()) {
            // Cart was emptied between page load and submit.
            FlashService::set(gettext('Your cart is empty. Add people to your cart first.'), 'warning');
        } else {
            // GroupID supplied but the group was not found (deleted since page load).
            FlashService::set(gettext('The selected group was not found. Please select a valid group.'), 'danger');
        }
    }
    // No message for $iGroupID === 0: the browser-side 'required' attribute
    // prevents submission without a selection; no server-side flash needed.
    return $response
        ->withHeader('Location', SystemURLs::getRootPath() . '/groups/cart/add')
        ->withStatus(302);
})->add(new CSRFMiddleware());
