<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\EmailLogService;
use ChurchCRM\Service\EmailSignInService;
use ChurchCRM\Slim\Middleware\Request\Auth\EmailRoleAuthMiddleware;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;
use Slim\Views\PhpRenderer;

$app->group('/email', function (RouteCollectorProxy $group): void {
    $group->get('/dashboard', 'getPeopleEmailDashboard');
    $group->get('/duplicate', 'getPeopleDuplicateEmails');
    $group->get('/missing', 'getPeopleWithoutEmails');
    $group->get('', 'getPeopleEmailDashboard');
    $group->get('/', 'getPeopleEmailDashboard');
})->add(EmailRoleAuthMiddleware::class);

function getPeopleEmailDashboard(Request $request, Response $response, array $args): Response
{
    $renderer = new PhpRenderer(__DIR__ . '/../views/email/');
    $user = AuthenticationManager::getCurrentUser();

    $pageArgs = [
        'sRootPath'          => SystemURLs::getRootPath(),
        'sPageTitle'         => gettext('Email'),
        'aBreadcrumbs'       => PageHeader::breadcrumbs([
            [gettext('People'), '/people/dashboard'],
            [gettext('Email')],
        ]),
        'sPageHeaderButtons' => PageHeader::buttons([
            ['label' => gettext('Email Settings'), 'url' => '/admin/email', 'icon' => 'fa-sliders', 'adminOnly' => !$user->isManageEmailSettingsEnabled()],
        ]),
        'bEmailEnabled'      => SystemConfig::getBooleanValue('bEnabledEmail'),
        'canManageEmailSettings' => $user->isManageEmailSettingsEnabled(),
        'emailLog'           => [
            'facets'         => (new EmailLogService())->getLogFacets($user->canReadCommunicationLog() ? null : (int) $user->getId()),
            'pageUrl'        => '/people/email',
            'showSender'     => $user->canReadCommunicationLog(),
            'canDeleteQueue' => false,
        ],
    ];

    return $renderer->render($response, 'dashboard.php', $pageArgs);
}

function getPeopleDuplicateEmails(Request $request, Response $response, array $args): Response
{
    $renderer = new PhpRenderer(__DIR__ . '/../views/email/');

    return $renderer->render($response, 'duplicate.php', [
        'sRootPath'    => SystemURLs::getRootPath(),
        'sPageTitle'   => gettext('Duplicate Emails'),
        'sPageSubtitle' => gettext('Personal email addresses shared by more than one person'),
        'canMerge'     => AuthenticationManager::getCurrentUser()->isAdmin(),
        'canFixSignInEmail' => AuthenticationManager::getCurrentUser()->isEditRecordsEnabled(),
        'memberSignInOn' => EmailSignInService::isEnabled(),
        'aBreadcrumbs' => PageHeader::breadcrumbs([
            [gettext('People'), '/people/dashboard'],
            [gettext('People Reports'), '/people/reports'],
            [gettext('Duplicate Emails')],
        ]),
    ]);
}

function getPeopleWithoutEmails(Request $request, Response $response, array $args): Response
{
    $renderer = new PhpRenderer(__DIR__ . '/../views/email/');

    return $renderer->render($response, 'without.php', [
        'sRootPath'     => SystemURLs::getRootPath(),
        'sPageTitle'    => gettext('People Without Emails'),
        'sPageSubtitle' => gettext('People with no personal or work email on record'),
        'aBreadcrumbs'  => PageHeader::breadcrumbs([
            [gettext('People'), '/people/dashboard'],
            [gettext('People Reports'), '/people/reports'],
            [gettext('People Without Emails')],
        ]),
    ]);
}
