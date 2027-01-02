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
    /**
     * @OA\Get(path="/reports/money-in-out", operationId="getMoneyInOutReport", summary="Money In and Out report page", tags={"Finance"},
     *     description="HTML page of gifts received and money spent, by fund and expense category. Requires the Finance permission. Period precedence: when both `from` and `to` are valid ISO dates they win (swapped if reversed) and `fyid` is ignored; otherwise `fyid` selects the fiscal year; otherwise the current fiscal year applies.",
     *     @OA\Parameter(name="fyid", in="query", description="Fiscal year ID (1-200). Used when `from` and `to` are not both valid.", @OA\Schema(type="integer", minimum=1, maximum=200)),
     *     @OA\Parameter(name="from", in="query", description="First date, inclusive (Y-m-d). Used only together with `to`.", @OA\Schema(type="string", format="date")),
     *     @OA\Parameter(name="to", in="query", description="Last date, inclusive (Y-m-d). Used only together with `from`.", @OA\Schema(type="string", format="date")),
     *     @OA\Response(response=200, description="HTML report page", @OA\MediaType(mediaType="text/html", @OA\Schema(type="string"))),
     *     @OA\Response(response=401, description="Sign-in required"),
     *     @OA\Response(response=403, description="Finance permission required")
     * )
     */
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
            'fiscalYears' => ExpenseReportService::fiscalYears($period['fyid']),
            'report' => (new ExpenseReportService())->moneyInOut($period['from'], $period['to'], $period['fyid']),
        ]);
    });

    /**
     * @OA\Get(path="/reports/money-in-out/export", operationId="exportMoneyInOutReport", summary="Money In and Out report as CSV", tags={"Finance"},
     *     description="CSV download of the Money In and Out report: one row per fund (gifts received, spent, difference) with totals, then spending by category. Requires the Finance permission. Period precedence is the same as the report page.",
     *     @OA\Parameter(name="fyid", in="query", description="Fiscal year ID (1-200). Used when `from` and `to` are not both valid.", @OA\Schema(type="integer", minimum=1, maximum=200)),
     *     @OA\Parameter(name="from", in="query", description="First date, inclusive (Y-m-d). Used only together with `to`.", @OA\Schema(type="string", format="date")),
     *     @OA\Parameter(name="to", in="query", description="Last date, inclusive (Y-m-d). Used only together with `from`.", @OA\Schema(type="string", format="date")),
     *     @OA\Response(response=200, description="CSV attachment named money-in-out-FROM-TO.csv",
     *         @OA\Header(header="Content-Disposition", description="Attachment filename money-in-out-FROM-TO.csv", @OA\Schema(type="string")),
     *         @OA\MediaType(mediaType="text/csv", @OA\Schema(type="string"))),
     *     @OA\Response(response=401, description="Sign-in required"),
     *     @OA\Response(response=403, description="Finance permission required")
     * )
     */
    $group->get('/money-in-out/export', function (Request $request, Response $response): Response {
        $period = ExpenseReportService::period($request->getQueryParams());
        $report = (new ExpenseReportService())->moneyInOut($period['from'], $period['to'], $period['fyid']);
        $content = Bootstrapper::inChurchLocale(static function () use ($report): string {
            $export = new CsvExporter();
            $export->insertHeaders([gettext('Fund'), gettext('Gifts Received'), gettext('Spent'), gettext('Difference')]);
            foreach ($report['funds'] as $fund) {
                $export->insertRow([$fund['name'], $fund['received'], $fund['spent'], $fund['difference']], decimalColumns: [1, 2, 3]);
            }
            $export->insertRow([gettext('Total'), ...array_values($report['totals'])], decimalColumns: [1, 2, 3]);
            $export->insertRow([]);
            if ($report['budgeted']) {
                $export->insertRow([gettext('Category'), gettext('Budget'), gettext('Spent'), gettext('Left')]);
                foreach ($report['categories'] as $category) {
                    $export->insertRow([$category['name'], $category['budget'] ?? '', $category['spent'], $category['left'] ?? ''], decimalColumns: [1, 2, 3]);
                }
                $totals = $report['budgetTotals'];
                $export->insertRow([gettext('Total'), $totals['budget'], $report['totals']['spent'], $totals['left']], decimalColumns: [1, 2, 3]);
            } else {
                $export->insertRow([gettext('Category'), '', gettext('Spent')]);
                foreach ($report['categories'] as $category) {
                    $export->insertRow([$category['name'], '', $category['spent']], decimalColumns: [2]);
                }
                $export->insertRow([gettext('Total'), '', $report['totals']['spent']], decimalColumns: [2]);
            }

            return $export->getContent();
        });
        $response->getBody()->write($content);

        return $response->withHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->withHeader('Content-Disposition', 'attachment; filename="money-in-out-' . $period['from'] . '-' . $period['to'] . '.csv"')
            ->withHeader('Cache-Control', 'private, no-store');
    });
});
