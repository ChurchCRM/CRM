<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\EventQuery;
use ChurchCRM\Slim\Middleware\Request\Auth\AdminRoleAuthMiddleware;
use ChurchCRM\view\PageHeader;
use Propel\Runtime\ActiveQuery\Criteria;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;
use Slim\Views\PhpRenderer;

$app->group('/import', function (RouteCollectorProxy $group): void {
    $group->get('', function (Request $request, Response $response): Response {
        $renderer = new PhpRenderer(__DIR__ . '/../views/');

        return $renderer->render($response, 'import.php', [
            'sRootPath'     => SystemURLs::getRootPath(),
            'sPageTitle'    => gettext('Import Data'),
            'sPageSubtitle' => gettext('Import data from external sources'),
            'aBreadcrumbs'  => PageHeader::breadcrumbs([
                [gettext('Admin'), '/admin/'],
                [gettext('Set Up Your Data'), '/admin/setup'],
                [gettext('Import Data')],
            ]),
        ]);
    });

    $group->get('/people', function (Request $request, Response $response, array $_args): Response {
        $renderer = new PhpRenderer(__DIR__ . '/../views/');

        $pageArgs = [
            'sRootPath'     => SystemURLs::getRootPath(),
            'sPageTitle'    => gettext('Import People'),
            'sPageSubtitle' => gettext('Upload a CSV to create families and people in bulk.'),
            'aBreadcrumbs'  => PageHeader::breadcrumbs([
                [gettext('Admin'), '/admin/'],
                [gettext('Import Data'), '/admin/import'],
                [gettext('Import People')],
            ]),
            'sPageHeaderButtons' => PageHeader::buttons([
                ['label' => gettext('Import Attendance CSV'), 'url' => '/admin/import/attendance', 'icon' => 'fa-user-check'],
                ['label' => gettext('Download CSV Template'), 'url' => '/admin/api/import/csv/families', 'icon' => 'fa-download'],
                ['label' => gettext('Import Group Rosters'), 'url' => '/admin/import/rosters', 'icon' => 'fa-people-group'],
            ]),
        ];

        return $renderer->render($response, 'csv-import.php', $pageArgs);
    });

    $group->get('/attendance', function (Request $request, Response $response, array $_args): Response {
        $renderer = new PhpRenderer(__DIR__ . '/../views/');

        return $renderer->render($response, 'attendance-import.php', [
            'sRootPath'     => SystemURLs::getRootPath(),
            'sPageTitle'    => gettext('Import Attendance CSV'),
            'sPageSubtitle' => gettext('Check people in to an event from a scanner or kiosk export.'),
            'aBreadcrumbs'  => PageHeader::breadcrumbs([
                [gettext('Admin'), '/admin/'],
                [gettext('Import Attendance CSV')],
            ]),
            'events'        => EventQuery::create()
                ->filterByInActive(1, Criteria::NOT_EQUAL)
                ->orderByStart(Criteria::DESC)
                ->find(),
    $group->get('/rosters', function (Request $request, Response $response): Response {
        $renderer = new PhpRenderer(__DIR__ . '/../views/');
        return $renderer->render($response, 'csv-import.php', [
            'sRootPath' => SystemURLs::getRootPath(),
            'sPageTitle' => gettext('Import Group Rosters'),
            'sPageSubtitle' => gettext('Add people to groups from a CSV with one membership per row.'),
            'aBreadcrumbs' => PageHeader::breadcrumbs([
                [gettext('Admin'), '/admin/'],
                [gettext('Set Up Your Data'), '/admin/setup'],
                [gettext('Import Data'), '/admin/import'],
                [gettext('Import Group Rosters')],
            ]),
            'rosterImport' => true,
        ]);
    });
})->add(AdminRoleAuthMiddleware::class);
