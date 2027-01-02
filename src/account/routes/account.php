<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Authentication\Exceptions\PasswordChangeException;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Portal\PortalAccountPages;
use ChurchCRM\Service\LoginAsPersonHistoryService;
use ChurchCRM\Service\UserPermissionsService;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;
use ChurchCRM\Service\DashboardLandingService;
use ChurchCRM\Service\Export\ExportJobService;

$app->get('', 'viewOwnAccount');
$app->get('/', 'viewOwnAccount');
$app->get('/2fa', 'viewOwnTwoFactor');
$app->get('/exports', 'viewOwnExports');
$app->post('/exports/{id:[0-9]+}/delete', 'deleteOwnExport')->add(new CSRFMiddleware('export_delete'));
$app->post('/exports/{id:[0-9]+}/retry', 'retryOwnExport')->add(new CSRFMiddleware('export_retry'));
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

function viewOwnExports(Request $request, Response $response): Response
{
    $user = AuthenticationManager::getCurrentUser();
    $started = (string) ($request->getQueryParams()['started'] ?? '') === '1';

    return (new PhpRenderer(__DIR__ . '/../views/'))->render($response, 'exports.php', [
        'sRootPath' => SystemURLs::getRootPath(),
        'user' => $user,
        'exports' => (new ExportJobService())->listFor($user),
        'started' => $started,
    ]);
}

function deleteOwnExport(Request $request, Response $response, array $args): Response
{
    $service = new ExportJobService();
    $user = AuthenticationManager::getCurrentUser();
    $job = $service->owned((int) $args['id'], $user);
    if ($job === null) {
        $response->getBody()->write(gettext('Not found'));

        return $response->withStatus(404)->withHeader('Content-Type', 'text/plain; charset=UTF-8');
    }
    $service->delete($job);

    return $response->withStatus(303)->withHeader('Location', SystemURLs::getRootPath() . '/account/exports');
}

function retryOwnExport(Request $request, Response $response, array $args): Response
{
    $service = new ExportJobService();
    $user = AuthenticationManager::getCurrentUser();
    $job = $service->owned((int) $args['id'], $user);
    if ($job === null) {
        $response->getBody()->write(gettext('Not found'));

        return $response->withStatus(404)->withHeader('Content-Type', 'text/plain; charset=UTF-8');
    }
    $status = (string) $job->getStatus();
    if ($status !== ExportJobService::PENDING && $status !== ExportJobService::RUNNING) {
        $service->retry($job);
    }

    return $response->withStatus(303)->withHeader('Location', SystemURLs::getRootPath() . '/account/exports?started=1');
}

function viewOwnTwoFactor(Request $request, Response $response): Response
{
    return (new PhpRenderer(__DIR__ . '/../views/'))->render($response, 'two-factor.php', [
        'sRootPath' => SystemURLs::getRootPath(),
        'user' => AuthenticationManager::getCurrentUser(),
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
