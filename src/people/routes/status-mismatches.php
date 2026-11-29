<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\FamilyStatusReportService;
use ChurchCRM\Slim\Middleware\Request\Auth\EditRecordsRoleAuthMiddleware;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;

$app->get('/status-mismatches', function (Request $request, Response $response): Response {
    $renderer = new PhpRenderer(__DIR__ . '/../views/');
    $report = new FamilyStatusReportService();

    return $renderer->render($response, 'status-mismatches.php', [
        'sRootPath' => SystemURLs::getRootPath(),
        'sPageTitle' => gettext('Status Mismatches'),
        'sPageSubtitle' => gettext('Families and people whose active status disagrees'),
        'aBreadcrumbs' => PageHeader::breadcrumbs([
            [gettext('People'), '/people/dashboard'],
            [gettext('Status Mismatches')],
        ]),
        'families' => $report->getActiveFamiliesWithoutActivePeople(),
        'people' => $report->getActivePeopleInInactiveFamilies(),
    ]);
})->add(EditRecordsRoleAuthMiddleware::class);
