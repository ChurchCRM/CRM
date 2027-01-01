<?php

use ChurchCRM\Bootstrapper;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\ExpenseReportService;
use ChurchCRM\Utils\CsvExporter;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;
use Slim\Views\PhpRenderer;

$app->group('/reports', function (RouteCollectorProxy $group): void {
    $group->get('/money-in-out', function (Request $request, Response $response): Response {
        $period = ExpenseReportService::period($request->getQueryParams());

        return (new PhpRenderer(__DIR__ . '/../views/'))->render($response, 'reports/money-in-out.php', [
            'sRootPath' => SystemURLs::getRootPath(),
            'sPageTitle' => gettext('Money In and Out'),
            'sPageSubtitle' => gettext('Gifts received and money spent, by fund and category.'),
            'aBreadcrumbs' => PageHeader::breadcrumbs([
                [gettext('Financial Reports'), '/finance/reports'],
                [gettext('Money In and Out')],
            ]),
            'period' => $period,
            'fiscalYears' => ExpenseReportService::fiscalYears(),
            'report' => (new ExpenseReportService())->moneyInOut($period['from'], $period['to']),
        ]);
    });

    $group->get('/money-in-out/export', function (Request $request, Response $response): Response {
        $period = ExpenseReportService::period($request->getQueryParams());
        $report = (new ExpenseReportService())->moneyInOut($period['from'], $period['to']);
        $content = Bootstrapper::inChurchLocale(static function () use ($report): string {
            $export = new CsvExporter();
            $export->insertHeaders([gettext('Fund'), gettext('Gifts Received'), gettext('Spent'), gettext('Difference')]);
            foreach ($report['funds'] as $fund) {
                $export->insertRow([$fund['name'], $fund['received'], $fund['spent'], $fund['difference']], decimalColumns: [1, 2, 3]);
            }
            $export->insertRow([gettext('Total'), ...array_values($report['totals'])], decimalColumns: [1, 2, 3]);
            $export->insertRow([]);
            $export->insertRow([gettext('Category'), '', gettext('Spent')]);
            foreach ($report['categories'] as $category) {
                $export->insertRow([$category['name'], '', $category['spent']], decimalColumns: [2]);
            }
            $export->insertRow([gettext('Total'), '', $report['totals']['spent']], decimalColumns: [2]);
            return $export->getContent();
        });
        $response->getBody()->write($content);

        return $response->withHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->withHeader('Content-Disposition', 'attachment; filename="money-in-out-' . $period['from'] . '-' . $period['to'] . '.csv"')
            ->withHeader('Cache-Control', 'private, no-store');
    });
});
