<?php

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\DepositQuery;
use ChurchCRM\model\ChurchCRM\DonationFundQuery;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\Service\FinanceAuditService;
use ChurchCRM\Service\FinancialService;
use ChurchCRM\Service\FamilyPledgeSummaryService;
use ChurchCRM\Service\UndepositedPaymentService;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\FiscalYearUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\RedirectUtils;
use ChurchCRM\view\FinanceHistoryPresenter;
use ChurchCRM\view\PageHeader;
use Propel\Runtime\ActiveQuery\Criteria;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;
use Slim\Views\PhpRenderer;

/**
 * Pledges live under /finance/pledge and payments under /finance/payment. Both share the
 * editor and detail views; the route group decides the type. The module's
 * FinanceRoleAuthMiddleware refuses users without finance rights before any handler
 * runs, so a redirect below never tells such a user what type a group key is.
 */

/**
 * Pledge/Payment editor — create mode.
 * personId starts on that person's family with the gift credited to them (their family alone
 * when gifts are not credited to people).
 */
$renderNewEditor = function (Request $request, Response $response, string $type): Response {
    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    $queryParams = $request->getQueryParams();
    $depositId = isset($queryParams['depositId']) ? (int) $queryParams['depositId'] : 0;
    $familyId = isset($queryParams['familyId']) ? (int) $queryParams['familyId'] : 0;
    $giver = isset($queryParams['personId']) ? PersonQuery::create()->findPk((int) $queryParams['personId']) : null;
    if ($giver !== null && !empty($giver->getFamId())) {
        $familyId = (int) $giver->getFamId();
    }
    if (!SystemConfig::getBooleanValue('bFinanceShowGivenBy')) {
        $giver = null;
    }
    $linkBack = RedirectUtils::getLinkBackFromRequest('');

    // Active donation funds
    $funds = DonationFundQuery::create()
        ->filterByActive('true')
        ->orderByOrder()
        ->find();

    // Open deposits for dropdown (Payments only)
    $openDeposits = DepositQuery::create()
        ->filterByClosed(0)
        ->orderByDate(Criteria::DESC)
        ->find();

    // Fiscal years for dropdown
    $currentFyId = FiscalYearUtils::getCurrentFiscalYearId();
    $fiscalYears = [];
    for ($fyId = 1; $fyId <= $currentFyId + 1; $fyId++) {
        $fiscalYears[$fyId] = \ChurchCRM\Service\FinancialService::formatFiscalYear($fyId);
    }

    // Pre-populate family name if familyId given
    $familyName = '';
    if ($familyId) {
        $family = FamilyQuery::create()->findPk($familyId);
        if ($family !== null) {
            $familyName = $family->getName();
        }
    }

    $enableNonDeductible = SystemConfig::getBooleanValue('bEnableNonDeductible');

    $pageArgs = [
        'sRootPath'          => SystemURLs::getRootPath(),
        'sPageTitle'         => $type === 'Pledge' ? gettext('New Pledge') : gettext('New Payment'),
        'sPageSubtitle'      => gettext('Record new pledges and payments'),
        'aBreadcrumbs'       => PageHeader::breadcrumbs([
            [gettext('Finance'), '/finance/'],
            [gettext('Pledges & Payments'), '/finance/pledge/dashboard'],
            [$type === 'Pledge' ? gettext('New Pledge') : gettext('New Payment')],
        ]),
        'type'               => $type,
        'groupKey'           => '',
        'familyId'           => $familyId,
        'familyName'         => $familyName,
        'depositId'          => $depositId,
        'funds'              => $funds,
        'openDeposits'       => $openDeposits,
        'fiscalYears'        => $fiscalYears,
        'currentFyId'        => $currentFyId,
        'enableNonDeductible' => $enableNonDeductible,
        'isEdit'             => false,
        'pledge'             => $giver === null ? null : ['personId' => (int) $giver->getId(), 'personName' => $giver->getFullName()],
        'linkBack'           => $linkBack,
    ];

    return $renderer->render($response, 'pledges/editor.php', $pageArgs);
};

/**
 * Pledge/Payment detail view, or the editor in edit mode when $edit is true.
 * A group of the other type gets a 302 to its own URL (the type is the record's
 * current one, so the move is not permanent), keeping the query string.
 */
$renderGroup = function (Request $request, Response $response, string $groupKey, string $routeType, bool $edit): Response {
    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    $financialService = new FinancialService();
    try {
        $pledge = $financialService->getPledgesByGroupKey($groupKey);
    } catch (\InvalidArgumentException) {
        return $response->withStatus(404);
    }

    $recordType = $pledge['pledgeOrPayment'] === Pledge::TYPE_PAYMENT ? Pledge::TYPE_PAYMENT : Pledge::TYPE_PLEDGE;
    if ($recordType !== $routeType) {
        $query = $request->getUri()->getQuery();

        return $response
            ->withHeader('Location', FinancialService::viewUrl($groupKey, $recordType, $edit) . ($query !== '' ? '?' . $query : ''))
            ->withStatus(302);
    }

    if (!$edit) {
        $pageArgs = [
            'sRootPath'     => SystemURLs::getRootPath(),
            'sPageTitle'    => $pledge['pledgeOrPayment'] === 'Pledge'
                ? gettext('Pledge Details')
                : gettext('Payment Details'),
            'sPageSubtitle' => gettext('View pledge or payment details'),
            'aBreadcrumbs'  => PageHeader::breadcrumbs([
                [gettext('Finance'), '/finance/'],
                [gettext('Pledges & Payments'), '/finance/pledge/dashboard'],
                [$pledge['pledgeOrPayment'] === 'Pledge' ? gettext('Pledge') : gettext('Payment')],
            ]),
            'pledge'        => $pledge,
            'history'       => (new FinanceHistoryPresenter())->present(
                (new FinanceAuditService())->history(FinanceAuditService::ENTITY_PLEDGE_GROUP, $groupKey)
            ),
        ];

        return $renderer->render($response, 'pledges/detail.php', $pageArgs);
    }

    $type = $pledge['pledgeOrPayment'];
    $familyId = $pledge['familyId'];
    $familyName = $pledge['familyName'];
    $depositId = $pledge['depositId'] ?? 0;

    // Defence-in-depth: if this payment belongs to a closed deposit, editing
    // is not permitted — redirect to the read-only detail view.
    if ($depositId > 0) {
        $deposit = DepositQuery::create()->findOneById($depositId);
        if ($deposit !== null && $deposit->getClosed()) {
            return $response
                ->withHeader('Location', FinancialService::viewUrl($groupKey, $routeType))
                ->withStatus(302);
        }
    }

    $linkBack = RedirectUtils::getLinkBackFromRequest('');

    // Active donation funds
    $funds = DonationFundQuery::create()
        ->filterByActive('true')
        ->orderByOrder()
        ->find();

    // Open deposits for dropdown (Payments only)
    $openDeposits = DepositQuery::create()
        ->filterByClosed(0)
        ->orderByDate(Criteria::DESC)
        ->find();

    // Fiscal years for dropdown
    $currentFyId = FiscalYearUtils::getCurrentFiscalYearId();
    $fiscalYears = [];
    for ($fyId = 1; $fyId <= $currentFyId + 1; $fyId++) {
        $fiscalYears[$fyId] = \ChurchCRM\Service\FinancialService::formatFiscalYear($fyId);
    }

    $enableNonDeductible = SystemConfig::getBooleanValue('bEnableNonDeductible');

    $pageArgs = [
        'sRootPath'          => SystemURLs::getRootPath(),
        'sPageTitle'         => $type === 'Pledge' ? gettext('Edit Pledge') : gettext('Edit Payment'),
        'sPageSubtitle'      => gettext('Edit existing pledge or payment'),
        'aBreadcrumbs'       => PageHeader::breadcrumbs([
            [gettext('Finance'), '/finance/'],
            [gettext('Pledges & Payments'), '/finance/pledge/dashboard'],
            [$type === 'Pledge' ? gettext('Edit Pledge') : gettext('Edit Payment')],
        ]),
        'type'               => $type,
        'groupKey'           => $groupKey,
        'familyId'           => $familyId,
        'familyName'         => $familyName,
        'depositId'          => $depositId,
        'funds'              => $funds,
        'openDeposits'       => $openDeposits,
        'fiscalYears'        => $fiscalYears,
        'currentFyId'        => $currentFyId,
        'enableNonDeductible' => $enableNonDeductible,
        'isEdit'             => true,
        'pledge'             => $pledge,
        'linkBack'           => $linkBack,
    ];

    return $renderer->render($response, 'pledges/editor.php', $pageArgs);
};

$app->group('/pledge', function (RouteCollectorProxy $group) use ($renderNewEditor, $renderGroup): void {

    // Pledge Dashboard - Family pledge summary with fund breakdown
    $group->get('/dashboard', function (Request $request, Response $response): Response {
        $service = new FamilyPledgeSummaryService();
        
        // Get fiscal year from query param or use current
        $queryParams = $request->getQueryParams();
        $fyid = isset($queryParams['fyid']) ? (int) $queryParams['fyid'] : $service->getCurrentFiscalYearId();
        
        // Get the data
        $pledgeData = $service->getFamilyPledgesByFiscalYear($fyid);
        $availableYears = $service->getAvailableFiscalYears();
        $currentFyid = $service->getCurrentFiscalYearId();
        
        $renderer = new PhpRenderer(__DIR__ . '/../views/');
        
        $pageArgs = [
            'sRootPath' => SystemURLs::getRootPath(),
            'sPageTitle' => gettext('Pledge Dashboard'),
            'sPageSubtitle' => gettext('Track family pledges and fund contributions by fiscal year'),
            'sPageHeaderButtons' => PageHeader::buttons([
                ['label' => gettext('Manage Funds'), 'url' => '/finance/funds', 'icon' => 'fa-piggy-bank'],
            ]),
            'aBreadcrumbs' => PageHeader::breadcrumbs([
                [gettext('Finance'), '/finance/'],
                [gettext('Pledge Dashboard')],
            ]),
            'familyPledges' => $pledgeData['families'],
            'fundTotals' => $pledgeData['fund_totals'],
            'categoryTotals' => $pledgeData['category_totals'],
            'totalPledges' => $pledgeData['total_pledges'],
            'totalPayments' => $pledgeData['total_payments'],
            'overallTotals' => $pledgeData['overall_totals'],
            'availableYears' => $availableYears,
            'selectedFyid' => $fyid,
            'currentFyid' => $currentFyid,
        ];

        return $renderer->render($response, 'reports/pledge-dashboard.php', $pageArgs);
    });

    // Family Pledge Summary page (alternative simpler view)
    $group->get('/family-summary', function (Request $request, Response $response): Response {
        $service = new FamilyPledgeSummaryService();
        
        // Get fiscal year from query param or use current
        $queryParams = $request->getQueryParams();
        $fyid = isset($queryParams['fyid']) ? (int) $queryParams['fyid'] : $service->getCurrentFiscalYearId();
        
        // Get the data
        $pledgeData = $service->getFamilyPledgesByFiscalYear($fyid);
        $availableYears = $service->getAvailableFiscalYears();
        $currentFyid = $service->getCurrentFiscalYearId();
        
        $renderer = new PhpRenderer(__DIR__ . '/../views/');
        
        $pageArgs = [
            'sRootPath' => SystemURLs::getRootPath(),
            'sPageTitle' => gettext('Pledge Dashboard'),
            'sPageSubtitle' => gettext('View family pledge summaries and fund allocations'),
            'aBreadcrumbs' => PageHeader::breadcrumbs([
                [gettext('Finance'), '/finance/'],
                [gettext('Family Pledge Summary')],
            ]),
            'familyPledges' => $pledgeData['families'],
            'fundTotals' => $pledgeData['fund_totals'],
            'totalPledges' => $pledgeData['total_pledges'],
            'availableYears' => $availableYears,
            'selectedFyid' => $fyid,
            'currentFyid' => $currentFyid,
        ];

        return $renderer->render($response, 'pledges/family-summary.php', $pageArgs);
    });

    /**
     * Pledge editor — create mode.
     * GET /finance/pledge/new[?depositId=N][&familyId=N | &personId=N]
     * The old ?type=Payment form moved to /finance/payment/new for good: 301 there,
     * keeping every other parameter.
     */
    $group->get('/new', function (Request $request, Response $response) use ($renderNewEditor): Response {
        $queryParams = $request->getQueryParams();
        // A bare /finance/pledge/new opens a pledge; set the default to Pledge::TYPE_PAYMENT to send it to the payment page.
        $type = $queryParams['type'] ?? Pledge::TYPE_PLEDGE;
        if ($type === Pledge::TYPE_PAYMENT) {
            unset($queryParams['type']);
            $query = http_build_query($queryParams, '', '&', PHP_QUERY_RFC3986);

            return $response
                ->withHeader('Location', SystemURLs::getRootPath() . '/finance/payment/new' . ($query !== '' ? '?' . $query : ''))
                ->withStatus(301);
        }

        return $renderNewEditor($request, $response, Pledge::TYPE_PLEDGE);
    });

    // GET /finance/pledge/{groupKey}: pledge detail view.
    $group->get('/{groupKey}', function (Request $request, Response $response, array $args) use ($renderGroup): Response {
        return $renderGroup($request, $response, $args['groupKey'], Pledge::TYPE_PLEDGE, false);
    });

    // GET /finance/pledge/{groupKey}/edit: pledge editor, edit mode.
    $group->get('/{groupKey}/edit', function (Request $request, Response $response, array $args) use ($renderGroup): Response {
        return $renderGroup($request, $response, $args['groupKey'], Pledge::TYPE_PLEDGE, true);
    });
});

$app->group('/payment', function (RouteCollectorProxy $group) use ($renderNewEditor, $renderGroup): void {
    // GET /finance/payment/new[?depositId=N][&familyId=N | &personId=N][&linkBack=...]: payment editor, create mode.
    $group->get('/new', function (Request $request, Response $response) use ($renderNewEditor): Response {
        return $renderNewEditor($request, $response, Pledge::TYPE_PAYMENT);
    });

    // GET /finance/payment/undeposited[?from=&to=&imported=1&depositId=N]: payments on no deposit, from any year.
    $group->get('/undeposited', function (Request $request, Response $response): Response {
        $queryParams = $request->getQueryParams();
        $from = DateTimeUtils::parseIsoDate($queryParams['from'] ?? '');
        $to = DateTimeUtils::parseIsoDate($queryParams['to'] ?? '');
        $withImported = ($queryParams['imported'] ?? '') === '1';
        $requestedDepositId = $queryParams['depositId'] ?? null;
        $depositId = is_string($requestedDepositId) ? InputUtils::filterInt($requestedDepositId) : 0;

        $renderer = new PhpRenderer(__DIR__ . '/../views/');

        return $renderer->render($response, 'payments/undeposited.php', [
            'sRootPath'       => SystemURLs::getRootPath(),
            'sPageTitle'      => gettext('Payments Not on a Deposit'),
            'sPageSubtitle'   => gettext('Payments that are not on any deposit, from any year.'),
            'aBreadcrumbs'    => PageHeader::breadcrumbs([
                [gettext('Finance'), '/finance/'],
                [gettext('Deposits'), '/finance/deposit/search'],
                [gettext('Payments Not on a Deposit')],
            ]),
            'from'            => $from,
            'to'              => $to,
            'withImported'    => $withImported,
            'targetDepositId' => $depositId > 0 ? $depositId : null,
            'listing'         => (new UndepositedPaymentService())->list($from, $to, $withImported),
            'openDeposits'    => DepositQuery::create()->filterByClosed(0)->orderByDate(Criteria::DESC)->find(),
        ]);
    });

    // GET /finance/payment/{groupKey}: payment detail view.
    $group->get('/{groupKey}', function (Request $request, Response $response, array $args) use ($renderGroup): Response {
        return $renderGroup($request, $response, $args['groupKey'], Pledge::TYPE_PAYMENT, false);
    });

    // GET /finance/payment/{groupKey}/edit: payment editor, edit mode.
    $group->get('/{groupKey}/edit', function (Request $request, Response $response, array $args) use ($renderGroup): Response {
        return $renderGroup($request, $response, $args['groupKey'], Pledge::TYPE_PAYMENT, true);
    });
});
