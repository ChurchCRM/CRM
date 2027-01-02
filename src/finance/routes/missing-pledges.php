<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\Export\ExportJobService;
use ChurchCRM\Service\Export\ExportKind;
use ChurchCRM\Service\MissingPledgesService;
use ChurchCRM\Utils\FiscalYearUtils;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;
use Slim\Views\PhpRenderer;

$app->group('/reports/missing-pledges', function (RouteCollectorProxy $group): void {
    $page = static function (Response $response, array $criteria, string $message = ''): Response {
        return (new PhpRenderer(__DIR__ . '/../views/'))->render($response, 'reports/missing-pledges.php', [
            'sRootPath' => SystemURLs::getRootPath(),
            'sPageTitle' => gettext('Missing Pledges'),
            'sPageSubtitle' => gettext('Find families that pledged in one fiscal year and not in another.'),
            'aBreadcrumbs' => PageHeader::breadcrumbs([
                [gettext('Financial Reports'), '/finance/reports'],
                [gettext('Missing Pledges')],
            ]),
            'fiscalYears' => MissingPledgesService::fiscalYears(),
            'criteria' => $criteria,
            'message' => $message,
        ]);
    };

    $group->get('', function (Request $request, Response $response) use ($page): Response {
        return $page($response, MissingPledgesService::criteriaFromQuery($request->getQueryParams()));
    });

    $group->get('/download', function (Request $request, Response $response) use ($page): Response {
        $query = $request->getQueryParams();
        $criteria = MissingPledgesService::criteriaFromQuery($query);
        $families = MissingPledgesService::families($criteria['pledgedFyId'], $criteria['missingFyId']);
        if ($families === []) {
            return $page($response, $criteria, sprintf(
                gettext('No active family pledged for %s without a pledge for %s.'),
                FiscalYearUtils::formatFiscalYearLabel($criteria['pledgedFyId']),
                FiscalYearUtils::formatFiscalYearLabel($criteria['missingFyId'])
            ));
        }

        return (new ExportJobService())->accept($request, $response, AuthenticationManager::getCurrentUser(), ExportKind::FINANCE_MISSING_PLEDGES, gettext('Missing Pledges'), [
            'pledgedFyId' => $criteria['pledgedFyId'],
            'missingFyId' => $criteria['missingFyId'],
            'output' => ($query['output'] ?? 'pdf') === 'csv' ? 'csv' : 'pdf',
        ]);
    });
});
