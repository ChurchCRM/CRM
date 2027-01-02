<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Authentication\Exceptions\PasswordChangeException;
use ChurchCRM\Authentication\WebAuthn\StaffPasskeySite;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\StaffPasskeyService;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Portal\PortalAccountPages;
use ChurchCRM\Service\LoginAsPersonHistoryService;
use ChurchCRM\Service\UserPermissionsService;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;
use ChurchCRM\Service\DashboardLandingService;

$app->get('', 'viewOwnAccount');
$app->get('/', 'viewOwnAccount');
$app->get('/2fa', 'viewOwnTwoFactor');
$app->get('/password', 'changeOwnPassword');
$app->post('/password', 'changeOwnPassword')->add(new CSRFMiddleware('user_change_password'));

function viewOwnAccount(Request $request, Response $response): Response
{
    $user = AuthenticationManager::getCurrentUser();

    return (new PhpRenderer(__DIR__ . '/../views/'))->render($response, 'account.php', [
        'sRootPath' => SystemURLs::getRootPath(),
        'user' => $user,
        'permissionGroups' => (new UserPermissionsService())->getEffectivePermissions($user),
        'loginAsPersonHistory' => $user->isAdmin() ? (new LoginAsPersonHistoryService())->cardForUser((int) $user->getId()) : null,
        'aBreadcrumbs' => PageHeader::breadcrumbs([[gettext('My Account')]]),
    ]);
}

function viewOwnTwoFactor(Request $request, Response $response): Response
{
    $user = AuthenticationManager::getCurrentUser();
    $passkeys = new StaffPasskeyService();
    $managementBlock = $passkeys->managementBlock($user);

    return (new PhpRenderer(__DIR__ . '/../views/'))->render($response, 'two-factor.php', [
        'sRootPath' => SystemURLs::getRootPath(),
        'user' => $user,
        'staffPasskeysEnabled' => StaffPasskeySite::isTurnedOn(),
        'staffPasskeys' => $passkeys->listForUser((int) $user->getId()),
        'staffPasskeyProblem' => $managementBlock ?? StaffPasskeySite::requestProblem($request),
        'staffPasskeyNeedsPassword' => $managementBlock === null && $passkeys->needsStepUp($user),
        'staffPasskeyCanAdd' => $managementBlock === null && StaffPasskeySite::isAvailable($request),
        'csrfToken' => CSRFUtils::generateToken(),
    ]);
}

function changeOwnPassword(Request $request, Response $response): Response
{
    $renderer = new PhpRenderer(__DIR__ . '/../views/');
    $user = AuthenticationManager::getCurrentUser();
    $isForced = $user->getNeedPasswordChange();
    $pageArgs = [
        'sRootPath' => SystemURLs::getRootPath(),
        'user' => $user,
        'isForced' => $isForced,
    ];

    if ($request->getMethod() === 'POST') {
        try {
            PortalAccountPages::applyPasswordChange($user, $request->getParsedBody());
            if ($isForced) {
                return $response->withStatus(302)->withHeader('Location', SystemURLs::getRootPath() . DashboardLandingService::signInPathFor($user));
            }

            return $renderer->render($response, 'password-changed.php', $pageArgs);
        } catch (PasswordChangeException $passwordChangeException) {
            $pageArgs['s' . $passwordChangeException->AffectedPassword . 'PasswordError'] = $passwordChangeException->getMessage();
        }
    }

    return $renderer->render($response, 'password.php', $pageArgs);
}
