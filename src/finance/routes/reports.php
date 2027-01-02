<?php

use ChurchCRM\Utils\PdfResponse;
use ChurchCRM\Utils\PdfFilename;
use ChurchCRM\Emails\GivingStatementEmail;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\Service\CanadianDonationReceiptService;
use ChurchCRM\Service\CanadianGiftReviewService;
use ChurchCRM\Service\FinanceReportOptions;
use ChurchCRM\Service\FinanceSessionService;
use ChurchCRM\Service\MpdfRenderer;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Service\GivingStatementService;
use ChurchCRM\Service\YearEndGivingService;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\CsvExporter;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Utils\RedirectUtils;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;
use Slim\Views\PhpRenderer;

$app->group('/reports', function (RouteCollectorProxy $group): void {

    // Financial Reports selection page
    $group->get('', function (Request $request, Response $response): Response {
        $renderer = new PhpRenderer(__DIR__ . '/../views/');

        $pageArgs = [
            'sRootPath' => SystemURLs::getRootPath(),
            'sPageTitle' => gettext('Financial Reports'),
            'sPageSubtitle' => gettext('Generate reports for giving statements, pledge tracking, and financial analysis.'),
            'aBreadcrumbs' => PageHeader::breadcrumbs([
                [gettext('Financial Reports')],
            ]),
        ];

        return $renderer->render($response, 'reports.php', $pageArgs);
    });

    // Year-end giving: the finance team's starting point for a year's statements.
    $group->get('/year-end', function (Request $request, Response $response): Response {
        $years = YearEndGivingService::years();
        $requested = InputUtils::filterInt($request->getQueryParams()['year'] ?? '');
        $year = YearEndGivingService::chooseYear(
            $years,
            $requested,
            FinanceSessionService::rememberedEndYear(),
            GivingStatementService::currentYear() - 1
        );
        if (in_array($requested, $years, true)) {
            FinanceSessionService::rememberEndYear($requested);
        }

        $renderer = new PhpRenderer(__DIR__ . '/../views/');

        return $renderer->render($response, 'reports/year-end.php', [
            'sRootPath' => SystemURLs::getRootPath(),
            'sPageTitle' => gettext('Year-End Giving'),
            'sPageSubtitle' => gettext('Check the year, set up the statement, then download.'),
            'aBreadcrumbs' => PageHeader::breadcrumbs([
                [gettext('Finance'), '/finance/'],
                [gettext('Year-End Giving')],
            ]),
            'sPageHeaderButtons' => PageHeader::buttons([
                ['label' => gettext('Statement Settings'), 'url' => '/finance/statements/settings', 'icon' => 'fa-cog'],
            ]),
            'years' => $years,
            'overview' => YearEndGivingService::overview($year),
        ]);
    });

    // Giving Statements page. The Canadian preview and issue render it again, with
    // the treasurer's answers kept, when a receipt cannot be made.
    $renderStatements = function (Response $response, array $query, string $canadianError = '', int $status = 200): Response {
        $canadianEnabled = GivingStatementService::isCanadianChurch();
        $canadian = ($query['template'] ?? '') === 'canadian' && $canadianEnabled;
        $canadianReview = [];
        $canadianPage = null;
        $canadianFresh = false;
        if (is_scalar($query['toPage'] ?? null)) {
            $query['page'] = (string) $query['toPage'];
        }
        $reviewing = ($query['review'] ?? '') === '1' || isset($query['toPage']);
        if ($canadian && ($reviewing || $canadianError !== '')) {
            // Check Again and a failed download re-check every family on the page, not only the included ones.
            $canadianPage = GivingStatementService::canadianPage($query);
            $reviewed = array_map(intval(...), array_filter(explode(',', is_scalar($query['reviewed'] ?? null) ? (string) $query['reviewed'] : '')));
            // A first review, or a new page, starts from the suggestions; Check Again keeps the answers.
            $canadianFresh = $reviewing && $reviewed !== $canadianPage['familyIds'];
            try {
                $canadianReview = GivingStatementService::canadianReview(GivingStatementService::canadianOptions(['family' => $canadianPage['familyIds']] + $query));
            } catch (InvalidArgumentException $error) {
                $canadianError = $canadianError !== '' ? $canadianError : $error->getMessage();
            }
        }
        $remembered = FinanceSessionService::rememberedEndYear();
        if ($remembered !== null && ($query['year'] ?? '') === '' && ($query['DateStart'] ?? '') === '' && ($query['DateEnd'] ?? '') === '') {
            $query['year'] = $remembered;
        }
        $criteria = GivingStatementService::criteriaFromQuery($query);
        $groups = ($query['preview'] ?? '') === '1'
            ? GivingStatementService::paymentsByStatement($criteria, GivingStatementService::statementMode($criteria))
            : null;
        $anonymous = $groups !== null ? GivingStatementService::anonymousPayments($criteria) : [];
        $summary = $groups !== null ? GivingStatementService::summary($groups, $anonymous) : null;
        $undepositedWarning = $groups !== null ? GivingStatementService::undepositedWarning($criteria) : '';
        $paymentsToConfirm = $groups !== null ? GivingStatementService::paymentsToConfirm($criteria, $groups) : [];

        $renderer = new PhpRenderer(__DIR__ . '/../views/');

        return $renderer->render($response->withStatus($status), 'reports/giving-statements.php', [
            'sRootPath' => SystemURLs::getRootPath(),
            'sPageTitle' => gettext('Giving Statements'),
            'sPageSubtitle' => gettext('Generate annual tax-deductible giving statements for donors. Can be printed or emailed.'),
            'aBreadcrumbs' => PageHeader::breadcrumbs([
                [gettext('Year-End Giving'), '/finance/reports/year-end'],
                [gettext('Giving Statements')],
            ]),
            'sPageHeaderButtons' => PageHeader::buttons(array_merge([
                ['label' => gettext('Statement Settings'), 'url' => '/finance/statements/settings', 'icon' => 'fa-cog'],
                ['label' => gettext('Report Settings'), 'url' => '/admin/system/report-settings', 'icon' => 'fa-signature'],
            ], $canadianEnabled ? [['label' => gettext('Receipt Register'), 'url' => '/finance/receipts', 'icon' => 'fa-book', 'adminOnly' => false]] : [])),
            'canadianEnabled' => $canadianEnabled,
            'canadian' => $canadian,
            'canadianReview' => $canadianReview,
            'canadianPage' => $canadianPage,
            'canadianFresh' => $canadianFresh,
            'canadianError' => $canadianError,
            'canadianIssueProblems' => $canadianReview !== [] ? CanadianDonationReceiptService::issuanceProblems((int) ($query['calendarYear'] ?? 0)) : [],
            'idempotencyKey' => bin2hex(random_bytes(16)),
            'query' => $query,
            'criteria' => $criteria,
            'scopeDescription' => GivingStatementService::scopeDescription($criteria),
            'summary' => $summary,
            'undepositedWarning' => $undepositedWarning,
            'paymentsToConfirm' => $paymentsToConfirm,
            'statementsBlocked' => GivingStatementService::statementsBlocked(),
            'downloadQuery' => http_build_query(array_diff_key($query, ['preview' => true, 'output' => true])),
            'classifications' => FinanceReportOptions::classifications(),
            'families' => FinanceReportOptions::families(),
            'people' => FinanceReportOptions::people(),
            'fundGroups' => FinanceReportOptions::fundGroups(),
            'deposits' => FinanceReportOptions::deposits(),
        ]);
    };

    // Giving Statements: choose filters, preview the result, then download.
    $group->map(['GET', 'POST'], '/giving-statements', function (Request $request, Response $response) use ($renderStatements): Response {
        $query = $request->getMethod() === 'POST' ? (array) $request->getParsedBody() : $request->getQueryParams();
        if ((($query['review'] ?? '') === '1' || isset($query['toPage'])) && !CSRFUtils::verifyRequest($query)) {
            return SlimUtils::renderErrorJSON($response, gettext('Invalid or missing CSRF token'), [], 403);
        }

        return $renderStatements($response, $query);
    });

    $group->map(['GET', 'POST'], '/giving-statements/gifts/{familyId:[0-9]+}/{year:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        $id = (int) $args['familyId'];
        $year = (int) $args['year'];
        try {
            GivingStatementService::canadianOptions(['calendarYear' => (string) $year, 'family' => [(string) $id]]);
        } catch (InvalidArgumentException $error) {
            return SlimUtils::renderErrorJSON($response, $error->getMessage(), [], 400);
        }
        $family = FamilyQuery::create()->findPk($id);
        if ($family === null) {
            return SlimUtils::renderErrorJSON($response, gettext('A selected family no longer exists.'), [], 404);
        }
        $payments = CanadianGiftReviewService::payments($id, $year);
        $review = CanadianGiftReviewService::reviewed($id, $year, $payments);
        $input = (array) $request->getParsedBody();
        $action = $input['giftAction'] ?? '';
        $assignments = is_array($input['groups'] ?? null) ? $input['groups'] : [];
        $details = is_array($input['details'] ?? null) ? $input['details'] : [];
        $groups = [];
        $grossByGroup = [];
        $error = '';
        $url = SystemURLs::getRootPath() . "/finance/reports/giving-statements/gifts/$id/$year";
        if ($request->getMethod() === 'POST') {
            if (!CSRFUtils::verifyRequest($input)) {
                return SlimUtils::renderErrorJSON($response, gettext('Invalid or missing CSRF token'), [], 403);
            }
            try {
                if (array_key_exists('giftReviewPayload', $input)) {
                    $payload = is_string($input['giftReviewPayload']) ? json_decode($input['giftReviewPayload'], true, 8) : null;
                    if (!is_array($payload['groups'] ?? null) || !is_array($payload['details'] ?? null)) {
                        throw new InvalidArgumentException(gettext('Invalid request data'));
                    }
                    $assignments = $payload['groups'];
                    $details = $payload['details'];
                }
                if (!in_array($action, ['organize', 'save', 'separate-zero'], true)) {
                    throw new InvalidArgumentException(gettext('Invalid request data'));
                }
                if (($input['giftToken'] ?? null) !== $review['token']) {
                    $assignments = $details = [];
                    throw new InvalidArgumentException(gettext('The payments changed. Review the current payments before saving.'));
                }
                if (in_array($action, ['save', 'separate-zero'], true)) {
                    CanadianGiftReviewService::save($id, $year, $review['token'], $assignments, $details, $action === 'separate-zero');

                    return $response->withHeader('Location', $url . '?saved=1')->withStatus(303);
                }
            } catch (InvalidArgumentException | UnexpectedValueException $failure) {
                $error = $failure->getMessage();
            }
            if (in_array($action, ['organize', 'save'], true) && $assignments !== []) {
                try {
                    $groups = CanadianGiftReviewService::groups($payments, $assignments);
                    foreach ($groups as $anchor => $rows) {
                        $grossByGroup[$anchor] = CanadianGiftReviewService::groupGross($rows, $rows[$anchor]->getDate('Y-m-d'));
                    }
                } catch (InvalidArgumentException $failure) {
                    $error = $failure->getMessage();
                    $groups = [];
                }
            }
        }
        $saved = [];
        foreach ($review['gifts'] as $gift) {
            $saved[implode(',', array_keys($gift['source_cents']))] = $gift;
        }
        if ($assignments === []) {
            foreach ($review['gifts'] as $gift) {
                $ids = array_keys($gift['source_cents']);
                foreach ($ids as $paymentId) {
                    $assignments[$paymentId] = $ids[0];
                }
            }
        }

        return (new PhpRenderer(__DIR__ . '/../views/'))->render($response->withStatus($error === '' ? 200 : 400), 'receipts/review-gifts.php', [
            'sPageTitle' => gettext('Review Gifts and Advantages'),
            'sPageSubtitle' => $family->getName() . ' — ' . $year,
            'aBreadcrumbs' => PageHeader::breadcrumbs([
                [gettext('Giving Statements'), '/finance/reports/giving-statements?template=canadian'],
                [gettext('Review Gifts and Advantages')],
            ]),
            'url' => $url,
            'rows' => array_column(GivingStatementService::canadianGiftRows($payments), null, 'id'),
            'assignments' => $assignments,
            'details' => $details,
            'groups' => $groups,
            'grossByGroup' => $grossByGroup,
            'savedGifts' => $saved,
            'giftReview' => $review,
            'saved' => ($request->getQueryParams()['saved'] ?? '') === '1',
            'error' => $error,
        ]);
    });

    // The preview popup: the same summary as ?preview=1. The filters arrive in a POST body so a long family selection does not hit a URL length limit.
    $group->map(['GET', 'POST'], '/giving-statements/preview', function (Request $request, Response $response): Response {
        $input = $request->getMethod() === 'POST' ? (array) $request->getParsedBody() : $request->getQueryParams();

        $criteria = GivingStatementService::criteriaFromQuery($input);
        $groups = GivingStatementService::paymentsByStatement($criteria, GivingStatementService::statementMode($criteria));
        $anonymous = GivingStatementService::anonymousPayments($criteria);

        return SlimUtils::renderJSON($response, GivingStatementService::summary($groups, $anonymous) + [
            'scope' => GivingStatementService::scopeDescription($criteria),
            'scopeCombined' => $criteria['personId'] > 0 && $criteria['familyIds'] !== [],
            'undepositedWarning' => GivingStatementService::undepositedWarning($criteria),
            'paymentsToConfirm' => GivingStatementService::paymentsToConfirm($criteria, $groups),
        ]);
    });

    $group->get('/giving-statements/sample', function (Request $request, Response $response): Response {
        $template = $request->getQueryParams()['template'] ?? (GivingStatementService::isCanadianChurch() ? 'canadian' : '');
        $pdf = (new MpdfRenderer())->renderToString('tax-report', fn (): array => $template === 'canadian' && GivingStatementService::isCanadianChurch()
            ? GivingStatementService::canadianSampleDocument() : GivingStatementService::sampleDocument());

        return PdfResponse::create($response, $pdf, 'GivingStatement-Sample');
    });

    // Giving Statement: PDF or CSV for the chosen filters, from the report form or a family link.
    $group->map(['GET', 'POST'], '/giving-statements/download', function (Request $request, Response $response) use ($renderStatements): Response {
        $input = $request->getMethod() === 'POST' ? (array) $request->getParsedBody() : $request->getQueryParams();
        if (($input['template'] ?? '') === 'canadian') {
            if ($request->getMethod() !== 'POST' || !CSRFUtils::verifyRequest($input)) {
                return SlimUtils::renderErrorJSON($response, gettext('A reviewed POST with a valid CSRF token is required.'), [], 403);
            }
            try {
                return PdfResponse::create($response, CanadianDonationReceiptService::draftPdf($input), 'CanadianReceipts-DRAFT-' . (int) ($input['calendarYear'] ?? 0));
            } catch (InvalidArgumentException $error) {
                // Show the review page again, with the answers kept and the reason named.
                return $renderStatements($response, $input, $error->getMessage(), 400);
            }
        }
        $criteria = GivingStatementService::criteriaFromQuery($input);
        $groups = GivingStatementService::paymentsByStatement($criteria, GivingStatementService::statementMode($criteria));
        $csv = ($input['output'] ?? 'pdf') === 'csv';
        // The export lists every gift in the run, so anonymous gifts join it although no statement carries them.
        $anonymous = $csv ? GivingStatementService::anonymousPayments($criteria) : [];
        if ($groups === [] && $anonymous === []) {
            RedirectUtils::redirect('finance/reports/giving-statements?' . http_build_query(array_merge($input, ['preview' => 1, 'output' => null])));
        }

        if (!$csv && GivingStatementService::statementsBlocked()) {
            RedirectUtils::redirect('finance/reports/giving-statements?' . http_build_query(array_merge($input, ['preview' => 1, 'output' => null])));
        }

        [$dateStart, $dateEnd] = GivingStatementService::period($criteria);
        if ($csv) {
            [$headers, $rows] = GivingStatementService::csv($groups, $anonymous, $criteria['singleDonorId']);
            $basename = GivingStatementService::isYearToDate($dateStart, $dateEnd, $criteria['asOf']) ? 'GivingStatement-YearToDate' : 'GivingStatement';
            CsvExporter::create($headers, $rows, $basename, 'UTF-8', true);

            return $response;
        }

        $families = GivingStatementService::families($groups, SystemConfig::getBooleanValue('bUseDonationEnvelopes'), $criteria['singleDonorId']);
        $pdf = (new MpdfRenderer())->renderToString('tax-report', fn (): array => GivingStatementService::document($families, $dateStart, $dateEnd, $criteria['remittance'], $criteria['asOf']));

        $label = GivingStatementService::fileLabel((int) substr($dateEnd, 0, 4), count($families) === 1 ? $families[0]['salutation'] : '');
        return PdfResponse::create($response, $pdf, $label);
    });

    // Issue the reviewed Canadian receipts into the register: one per family, each
    // stored as its retained original. The results page lists every family.
    $group->post('/giving-statements/issue', function (Request $request, Response $response) use ($renderStatements): Response {
        $input = (array) $request->getParsedBody();
        try {
            $results = CanadianDonationReceiptService::issue($input, is_string($input['idempotencyKey'] ?? null) ? $input['idempotencyKey'] : '');
        } catch (InvalidArgumentException $error) {
            return $renderStatements($response, $input, $error->getMessage(), 400);
        }

        return (new PhpRenderer(__DIR__ . '/../views/'))->render($response, 'receipts/issued.php', [
            'sRootPath' => SystemURLs::getRootPath(),
            'sPageTitle' => gettext('Issued Receipts'),
            'sPageSubtitle' => gettext('Each receipt is kept as its original PDF in the receipt register.'),
            'aBreadcrumbs' => PageHeader::breadcrumbs([
                [gettext('Year-End Giving'), '/finance/reports/year-end'],
                [gettext('Receipt Register'), '/finance/receipts'],
                [gettext('Issued Receipts')],
            ]),
            'results' => $results,
            'year' => (int) ($input['calendarYear'] ?? 0),
            'page' => GivingStatementService::canadianPage($input),
        ]);
    })->add(new CSRFMiddleware());

    // Email one family's giving statement for a year (Family profile → Finance menu).
    $group->post('/giving-statements/email', function (Request $request, Response $response): Response {
        $body = (array) $request->getParsedBody();
        $familyId = InputUtils::filterInt($body['familyId'] ?? '');
        $year = InputUtils::filterInt($body['year'] ?? '');
        $token = (string) ($body['csrf_token'] ?? '');

        $currentEndYear = GivingStatementService::currentYear();
        if ($familyId <= 0 || $year < 1991 || $year > $currentEndYear || !CSRFUtils::validateToken($token, 'tax_email_' . $year, true)) {
            RedirectUtils::redirect('finance/reports');
        }

        $family = FamilyQuery::create()->findPk($familyId);
        if ($family === null) {
            RedirectUtils::redirect('people/family/not-found?id=' . $familyId);
        }
        if (GivingStatementService::statementsBlocked()) {
            RedirectUtils::redirect('people/family/' . $familyId . '?TaxEmailError=ChurchName');
        }
        $emails = $family->getEmails();
        if (empty($emails)) {
            RedirectUtils::redirect('people/family/' . $familyId . '?TaxEmailError=NoEmail');
        }

        $criteria = GivingStatementService::criteriaFromQuery(['familyId' => $familyId, 'year' => $year]);
        $groups = GivingStatementService::paymentsByStatement($criteria, GivingStatementService::MODE_HOUSEHOLD);
        if ($groups === []) {
            RedirectUtils::redirect('people/family/' . $familyId . '?TaxEmailError=NoData');
        }

        $families = GivingStatementService::families($groups);
        $pdf = (new MpdfRenderer())->renderToString('tax-report', fn (): array => GivingStatementService::document($families, $criteria['dateStart'], $criteria['dateEnd'], false, $criteria['asOf']));

        $filename = PdfFilename::create(GivingStatementService::fileLabel($year, (string) $family->getName()));
        $mail = new GivingStatementEmail($emails, $family, $year, $pdf, $filename, $criteria['asOf']);

        if ($mail->send()) {
            RedirectUtils::redirect('people/family/' . $familyId . '?TaxEmailSent=' . $year);
        }
        LoggerUtils::getAppLogger()->error('Giving statement email failed to send', ['familyId' => $familyId, 'year' => $year]);
        RedirectUtils::redirect('people/family/' . $familyId . '?TaxEmailError=SendFailed');

        return $response;
    });

});
