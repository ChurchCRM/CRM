<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\GivingByPersonService;
use ChurchCRM\Utils\CsvExporter;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;
use Slim\Views\PhpRenderer;

$app->group('/reports/giving-by-person', function (RouteCollectorProxy $group): void {
    $group->get('', function (Request $request, Response $response): Response {
        $criteria = GivingByPersonService::criteriaFromQuery($request->getQueryParams());

        return (new PhpRenderer(__DIR__ . '/../views/'))->render($response, 'reports/giving-by-person.php', [
            'sRootPath' => SystemURLs::getRootPath(),
            'sPageTitle' => gettext('Giving by Person'),
            'sPageSubtitle' => gettext('What each person pledged and gave, by fund, for a fiscal year.'),
            'aBreadcrumbs' => PageHeader::breadcrumbs([
                [gettext('Financial Reports'), '/finance/reports'],
                [gettext('Giving by Person')],
            ]),
            'fiscalYears' => GivingByPersonService::fiscalYears(),
            'funds' => GivingByPersonService::funds(),
            'criteria' => $criteria,
            'rows' => GivingByPersonService::rows($criteria['fyId'], $criteria['fundId']),
        ]);
    });

    $group->get('/download', function (Request $request, Response $response): Response {
        $criteria = GivingByPersonService::criteriaFromQuery($request->getQueryParams());
        [$headers, $rows] = GivingByPersonService::csv(GivingByPersonService::rows($criteria['fyId'], $criteria['fundId']));
        CsvExporter::create($headers, $rows, GivingByPersonService::fileLabel($criteria['fyId'], $criteria['fundId']));

        return $response;
    });
});
