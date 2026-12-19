<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\EmailLogService;
use ChurchCRM\Slim\Middleware\Request\Auth\PermissionRoleAuthMiddleware;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;

$app->get('/email/log', function (Request $request, Response $response): Response {
    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    $pageArgs = [
        'sRootPath'          => SystemURLs::getRootPath(),
        'sPageTitle'         => gettext('Email Log'),
        'sPageSubtitle'      => gettext('Every email ChurchCRM sent, newest first'),
        'aBreadcrumbs'       => PageHeader::breadcrumbs([
            AuthenticationManager::getCurrentUser()->isAdmin() ? [gettext('Admin'), '/admin/'] : [gettext('Communication')],
            [gettext('Email Log')],
        ]),
        'sPageHeaderButtons' => PageHeader::buttons([
            ['label' => gettext('Email Settings'), 'url' => '/admin/email', 'icon' => 'fa-sliders'],
            ['label' => gettext('Email Debug'), 'url' => '/admin/email/debug', 'icon' => 'fa-stethoscope'],
        ]),
        'emailLog'           => [
            'facets'         => (new EmailLogService())->getLogFacets(),
            'pageUrl'        => '/admin/email/log',
            'showSender'     => true,
            'canDeleteQueue' => AuthenticationManager::getCurrentUser()->isAdmin(),
        ],
    ];

    return $renderer->render($response, 'email-log.php', $pageArgs);
})->add(new PermissionRoleAuthMiddleware('communication.log.read'));
