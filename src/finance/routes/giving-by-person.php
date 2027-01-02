<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\Export\ExportJobService;
use ChurchCRM\Service\Export\ExportKind;
use ChurchCRM\Service\GivingByPersonService;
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

        return (new ExportJobService())->accept($request, $response, AuthenticationManager::getCurrentUser(), ExportKind::FINANCE_GIVING_BY_PERSON, gettext('Giving by Person'), [
            'fyId' => $criteria['fyId'],
            'fundId' => $criteria['fundId'],
        ]);
    });
});
