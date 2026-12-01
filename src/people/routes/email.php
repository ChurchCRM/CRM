<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\Cart;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\EmailLogService;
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
    $isAdmin = $user->isAdmin();
    $emailEnabled = SystemConfig::isEmailEnabled();
    $facets = (new EmailLogService())->getLogFacets($isAdmin ? null : (int) $user->getId());

    $buttons = [];
    if ($emailEnabled) {
        $buttons[] = [
            'label' => gettext('Email All'),
            'icon' => 'fa-envelope',
            'class' => 'btn-primary',
            'adminOnly' => false,
            'js' => true,
            'data' => ['email-composer' => '', 'email-endpoint' => 'people/emails', 'email-title' => gettext('Email All Members')],
        ];
        if (Cart::countPeople() > 0) {
            $buttons[] = [
                'label' => gettext('Email Cart Members'),
                'icon' => 'fa-paper-plane',
                'adminOnly' => false,
                'js' => true,
                'data' => ['email-composer' => '', 'email-endpoint' => 'cart/emails', 'email-title' => gettext('Email Cart Members')],
            ];
        }
    }
    if ($isAdmin) {
        $buttons[] = ['label' => gettext('Email Settings'), 'url' => '/admin/email', 'icon' => 'fa-sliders'];
        $buttons[] = ['label' => gettext('Email Debug'), 'url' => '/admin/email/debug', 'icon' => 'fa-stethoscope'];
    }

    $pageArgs = [
        'sRootPath'          => SystemURLs::getRootPath(),
        'sPageTitle'         => gettext('Email'),
        'aBreadcrumbs'       => PageHeader::breadcrumbs([
            [gettext('People'), '/people/dashboard'],
            [gettext('Email')],
        ]),
        'sPageHeaderButtons' => PageHeader::buttons($buttons),
        'bEmailEnabled'      => $emailEnabled,
        'emailLog'           => [
            'facets'         => $facets,
            'pageUrl'        => '/people/email',
            'showSender'     => $isAdmin,
            'canDeleteQueue' => false,
            'empty'          => $facets['kinds'] === [],
            'emptyHint'      => $emailEnabled ? gettext('Use Email All to compose your first message.') : '',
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
        'aBreadcrumbs' => PageHeader::breadcrumbs([
            [gettext('People'), '/people/dashboard'],
            [gettext('Email'), '/people/email'],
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
            [gettext('Email'), '/people/email'],
            [gettext('People Without Emails')],
        ]),
    ]);
}
