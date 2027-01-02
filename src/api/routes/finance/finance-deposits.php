<?php

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Service\DepositReportService;
use ChurchCRM\Service\MpdfRenderer;
use ChurchCRM\Utils\PdfResponse;
use ChurchCRM\model\ChurchCRM\DepositQuery;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Service\DepositService;
use ChurchCRM\Service\FinancialService;
use ChurchCRM\Service\PledgeWriter;
use ChurchCRM\Utils\CsvExporter;
use ChurchCRM\Slim\Middleware\Api\DepositMiddleware;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\Middleware\InputSanitizationMiddleware;
use ChurchCRM\Slim\Middleware\Request\Auth\FinanceRoleAuthMiddleware;
use ChurchCRM\Slim\Middleware\RequestParameterValidationMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\FiscalYearUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;

$app->group('/deposits', function (RouteCollectorProxy $group): void {
    /**
     * @OA\Post(
     *     path="/deposits",
     *     summary="Create a new deposit (Finance role required)",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\RequestBody(required=true,
     *         @OA\JsonContent(
     *             required={"depositType"},
     *             @OA\Property(property="depositType", type="string", enum={"Bank","CreditCard","BankDraft"}),
     *             @OA\Property(property="depositComment", type="string"),
     *             @OA\Property(property="depositDate", type="string", format="date")
     *         )
     *     ),
     *     @OA\Response(response=200, description="Newly created deposit object",
     *         @OA\JsonContent(ref="#/components/schemas/Deposit")
     *     ),
     *     @OA\Response(response=400, description="Invalid or missing deposit type, or depositDate is not an ISO date (YYYY-MM-DD)"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Finance role required")
     * )
     */
    $group->post('', function (Request $request, Response $response, array $args): Response {
        $depositService = new DepositService();
        $input = $request->getParsedBody();
        $depositType = $input['depositType'];
        $depositComment = $input['depositComment'] ?? '';
        $depositDate = $input['depositDate'] ?? DateTimeUtils::getTodayDate();

        try {
            $deposit = $depositService->createDeposit($depositType, $depositComment, (string) $depositDate);
        } catch (\InvalidArgumentException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 400);
        }
        return SlimUtils::renderJSON($response, $deposit->toArray());
    })->add(new InputSanitizationMiddleware(['depositComment' => 'text']))
      ->add(new RequestParameterValidationMiddleware(enums: ['depositType' => ['Bank', 'CreditCard', 'BankDraft']]));

    /**
     * @OA\Get(
     *     path="/deposits/dashboard",
     *     summary="Get deposits for a time range (Finance role required)",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="days", in="query", required=false, description="Days window: 30|90|365 (default 90)", @OA\Schema(type="integer")),
     *     @OA\Parameter(name="from", in="query", required=false, description="ISO start date; with to, replaces days", @OA\Schema(type="string")),
     *     @OA\Parameter(name="to", in="query", required=false, description="ISO end date", @OA\Schema(type="string")),
     *     @OA\Parameter(name="all", in="query", required=false, description="Any value returns the whole history", @OA\Schema(type="string")),
     *     @OA\Response(response=200, description="Array of deposits within the requested time range",
     *         @OA\JsonContent(type="array", @OA\Items(ref="#/components/schemas/Deposit"))
     *     ),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Finance role required")
     * )
     */
    $group->get('/dashboard', function (Request $request, Response $response, array $args): Response {
        $queryParams = $request->getQueryParams();
        $days = isset($queryParams['days']) ? (int) $queryParams['days'] : 90;
        if (!in_array($days, [30, 90, 365], true)) {
            $days = 90;
        }

        $from = DateTimeUtils::parseIsoDate($queryParams['from'] ?? null);
        $to = DateTimeUtils::parseIsoDate($queryParams['to'] ?? null);
        $query = DepositQuery::create();
        if (isset($queryParams['all'])) {
            // whole history
        } elseif ($from !== '' || $to !== '') {
            $query->filterByDate(array_filter(['min' => $from, 'max' => $to]));
        } else {
            $query->filterByDate(['min' => DateTimeUtils::getRelativeDate("-{$days} days")]);
        }
        $list = $query->orderByDate()->find();

        return SlimUtils::renderJSON($response, $list->toArray());
    });

    /**
     * @OA\Get(
     *     path="/deposits/dashboard-by-fund",
     *     summary="Get payment totals per fund per day for a time range (Finance role required)",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="days", in="query", required=false, description="Days window: 30|90|365 (default 90)", @OA\Schema(type="integer")),
     *     @OA\Parameter(name="from", in="query", required=false, description="ISO start date; with to, replaces days", @OA\Schema(type="string")),
     *     @OA\Parameter(name="to", in="query", required=false, description="ISO end date", @OA\Schema(type="string")),
     *     @OA\Parameter(name="all", in="query", required=false, description="Any value returns the whole history", @OA\Schema(type="string")),
     *     @OA\Response(response=200, description="Per-fund daily totals: {dates: string[], funds: [{fundId, name, data}]}; funds with no payments in the window are omitted"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Finance role required")
     * )
     */
    $group->get('/dashboard-by-fund', function (Request $request, Response $response, array $args): Response {
        $queryParams = $request->getQueryParams();
        $days = isset($queryParams['days']) ? (int) $queryParams['days'] : 90;
        if (!in_array($days, [30, 90, 365], true)) {
            $days = 90;
        }

        // Same window as /deposits/dashboard: an explicit from/to pair wins, then
        // the days window, and ?all=1 means the whole history.
        $from = DateTimeUtils::parseIsoDate($queryParams['from'] ?? null);
        $to = DateTimeUtils::parseIsoDate($queryParams['to'] ?? null);
        if (isset($queryParams['all'])) {
            $fromDate = null;
            $toDate = null;
        } elseif ($from !== '' || $to !== '') {
            $fromDate = $from !== '' ? $from : null;
            $toDate = $to !== '' ? $to : null;
        } else {
            $fromDate = DateTimeUtils::getRelativeDate("-{$days} days");
            $toDate = null;
        }

        return SlimUtils::renderJSON($response, (new FinancialService())->getPaymentsByFundPerDay($fromDate, $toDate));
    });

    /**
     * @OA\Get(
     *     path="/deposits",
     *     summary="Get all deposits (Finance role required)",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="fyid", in="query", required=false, description="Fiscal year ID to filter by deposit date. Omit for the current fiscal year; 0 for all time.", @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="JSON array of deposits",
     *         @OA\JsonContent(type="array", @OA\Items(ref="#/components/schemas/Deposit"))
     *     ),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Finance role required")
     * )
     */
    $group->get(
        '',
        function (Request $request, Response $response, array $args): Response {
            $queryParams = $request->getQueryParams();
            // Omitted = current fiscal year, 0 = all time: the same rule as the deposit search page.
            $fyid = isset($queryParams['fyid']) ? (int) $queryParams['fyid'] : FiscalYearUtils::getCurrentFiscalYearId();
            $query = DepositQuery::create();
            if ($fyid > 0) {
                $fyDates = FiscalYearUtils::getFiscalYearDatesById($fyid);
                $query->filterByDate(['min' => $fyDates['startDate'], 'max' => $fyDates['endDate']]);
            }
            return SlimUtils::renderStringJSON($response, $query->find()->toJSON());
        }
    );

    /**
     * @OA\Get(
     *     path="/deposits/{id}",
     *     summary="Get a single deposit by ID (Finance role required)",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Deposit object",
     *         @OA\JsonContent(ref="#/components/schemas/Deposit")
     *     ),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Finance role required")
     * )
     */
    $group->get('/{id:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        return SlimUtils::renderJSON($response, $request->getAttribute('deposit')->toArray());
    })->add(DepositMiddleware::class);

    /**
     * @OA\Post(
     *     path="/deposits/{id}",
     *     summary="Update an existing deposit (Finance role required)",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\RequestBody(required=true,
     *         @OA\JsonContent(
     *             @OA\Property(property="depositType", type="string", enum={"Bank","CreditCard","BankDraft"}),
     *             @OA\Property(property="depositComment", type="string"),
     *             @OA\Property(property="depositDate", type="string", format="date"),
     *             @OA\Property(property="depositClosed", type="boolean")
     *         )
     *     ),
     *     @OA\Response(response=200, description="Updated deposit object",
     *         @OA\JsonContent(ref="#/components/schemas/Deposit")
     *     ),
     *     @OA\Response(response=400, description="Invalid or missing deposit type, or depositDate is not an ISO date (YYYY-MM-DD)"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Finance role required"),
     *     @OA\Response(response=409, description="depositClosed is false for a closed deposit; reopen it through /deposits/{id}/reopen")
     * )
     */
    $group->post('/{id:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        $input = $request->getParsedBody();
        $deposit = $request->getAttribute('deposit');
        $depositService = new DepositService();
        try {
            $depositService->setDeposit(
                (string) $input['depositType'],
                (string) ($input['depositComment'] ?? ''),
                (string) ($input['depositDate'] ?? ''),
                (int) $deposit->getId(),
                isset($input['depositClosed']) ? filter_var($input['depositClosed'], FILTER_VALIDATE_BOOLEAN) : null
            );
        } catch (\InvalidArgumentException | \UnexpectedValueException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 400);
        } catch (\DomainException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 409);
        }
        $deposit->reload();
        return SlimUtils::renderJSON($response, $deposit->toArray());
    })->add(new InputSanitizationMiddleware(['depositComment' => 'text']))
      ->add(new RequestParameterValidationMiddleware(enums: ['depositType' => ['Bank', 'CreditCard', 'BankDraft']]))
      ->add(DepositMiddleware::class);

    /**
     * @OA\Post(
     *     path="/deposits/{id}/reopen",
     *     summary="Reopen a closed deposit so its payments can be corrected; the reason goes to the deposit history (Finance role required)",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\RequestBody(required=true,
     *         @OA\JsonContent(
     *             required={"reason"},
     *             @OA\Property(property="reason", type="string")
     *         )
     *     ),
     *     @OA\Response(response=200, description="Reopened deposit object",
     *         @OA\JsonContent(ref="#/components/schemas/Deposit")
     *     ),
     *     @OA\Response(response=400, description="Reason is missing or blank"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Finance role required"),
     *     @OA\Response(response=404, description="Deposit not found"),
     *     @OA\Response(response=409, description="Deposit is already open")
     * )
     */
    $group->post('/{id:[0-9]+}/reopen', function (Request $request, Response $response, array $args): Response {
        $deposit = $request->getAttribute('deposit');
        try {
            (new DepositService())->reopenDeposit((int) $deposit->getId(), (string) ($request->getParsedBody()['reason'] ?? ''));
        } catch (\InvalidArgumentException | \UnexpectedValueException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 400);
        } catch (\DomainException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 409);
        }
        $deposit->reload();
        return SlimUtils::renderJSON($response, $deposit->toArray());
    })->add(new InputSanitizationMiddleware(['reason' => 'text']))
      ->add(new CSRFMiddleware())
      ->add(DepositMiddleware::class);

    /**
     * @OA\Get(
     *     path="/deposits/{id}/ofx",
     *     summary="Get OFX export data for a deposit (Finance role required)",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="OFX content for the deposit"),
     *     @OA\Response(response=404, description="Deposit not found"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Finance role required")
     * )
     */
    $group->get('/{id:[0-9]+}/ofx', function (Request $request, Response $response, array $args): Response {
        $deposit = $request->getAttribute('deposit');
        if (PledgeQuery::create()->filterByDepositPayments($deposit->getId())->filterOutGiftsInKind()->count() === 0) {
            return SlimUtils::renderJSON($response, ['message' => gettext('No Payments on this Deposit')], 404);
        }
        $OFX = $deposit->getOFX();
        header($OFX->header);
        return SlimUtils::renderJSON($response, ['content' => $OFX->content]);
    })->add(DepositMiddleware::class);

    /**
     * @OA\Get(
     *     path="/deposits/{id}/pdf",
     *     summary="Generate and stream a PDF report for a deposit (Finance role required)",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="PDF generated successfully"),
     *     @OA\Response(response=404, description="Deposit not found or has no payments"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Finance role required")
     * )
     */
    $group->get('/{id:[0-9]+}/pdf', function (Request $request, Response $response, array $args): Response {
        $id = (int) $args['id'];

        // If there are no payments for this deposit, return a controlled response
        $report = DepositReportService::report($id);
        if ($report === null) {
            // Some clients and probes use HEAD; respond with appropriate status without throwing
            if (strtoupper($request->getMethod()) === 'HEAD') {
                return $response->withStatus(404);
            }

            return SlimUtils::renderJSON($response, ['message' => gettext('No Payments on this Deposit')], 404);
        }

        $pdf = $request->getMethod() === 'HEAD' ? '' : (new MpdfRenderer())->renderToString('deposit', $report);

        return PdfResponse::create($response, $pdf, DepositReportService::fileLabel($id));
    })->add(DepositMiddleware::class);

    /**
     * @OA\Get(
     *     path="/deposits/csv",
     *     summary="Bulk-download a RFC 4180-compliant CSV of payments for multiple deposits (Finance role required)",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="ids", in="query", required=true,
     *         @OA\Schema(type="string"),
     *         description="Comma-separated list of deposit IDs, e.g. '1,2,3'"
     *     ),
     *     @OA\Response(response=200, description="CSV file attachment with payment data for all requested deposits"),
     *     @OA\Response(response=400, description="No valid deposit IDs provided"),
     *     @OA\Response(response=404, description="No payments found for the requested deposits"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Finance role required")
     * )
     */
    $group->get('/csv', function (Request $request, Response $response, array $args): Response {
        $queryParams  = $request->getQueryParams();
        $idsParam     = $queryParams['ids'] ?? '';
        $ids          = array_filter(array_map(intval(...), explode(',', $idsParam)), fn(int $id): bool => $id > 0);

        if ($ids === []) {
            return SlimUtils::renderErrorJSON($response, gettext('No valid deposit IDs provided'), [], 400);
        }

        $depositService = new DepositService();
        $rows = $depositService->getDepositsForExport(array_values($ids));

        if ($rows === []) {
            return SlimUtils::renderErrorJSON($response, gettext('No payments found for the selected deposits'), [], 404);
        }

        $filename = 'ChurchCRM-Deposits-' . date(SystemConfig::getValue('sDateFilenameFormat')) . '.csv';
        // Headers defined once in DepositService::EXPORT_HEADERS — all CSV endpoints share this list
        $headers  = array_map(gettext(...), DepositService::EXPORT_HEADERS);

        $exporter = new CsvExporter();
        $exporter->insertHeaders($headers);
        foreach ($rows as $row) {
            $exporter->insertRow(array_values($row));
        }

        $response = $response
            ->withHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"');
        $response->getBody()->write($exporter->getContent());

        return $response;
    });

    /**
     * @OA\Get(
     *     path="/deposits/{id}/csv",
     *     summary="Download a RFC 4180-compliant CSV of payments for a single deposit (Finance role required)",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="CSV file attachment with payment data"),
     *     @OA\Response(response=404, description="No payments found for this deposit"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Finance role required")
     * )
     */
    $group->get('/{id:[0-9]+}/csv', function (Request $request, Response $response, array $args): Response {
        $id = (int) $args['id'];

        $depositService = new DepositService();
        $rows = $depositService->getDepositsForExport([$id]);

        if ($rows === []) {
            return SlimUtils::renderJSON($response, ['message' => gettext('No Payments on this Deposit')], 404);
        }

        $filename = 'ChurchCRM-Deposit-' . $id . '-' . date(SystemConfig::getValue('sDateFilenameFormat')) . '.csv';
        $headers  = array_map(gettext(...), DepositService::EXPORT_HEADERS);

        $exporter = new CsvExporter();
        $exporter->insertHeaders($headers);
        foreach ($rows as $row) {
            $exporter->insertRow(array_values($row));
        }

        $response = $response
            ->withHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"');
        $response->getBody()->write($exporter->getContent());

        return $response;
    });

    /**
     * @OA\Delete(
     *     path="/deposits/{id}",
     *     summary="Delete a deposit (Finance role required)",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Deposit deleted successfully"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Finance role required"),
     *     @OA\Response(response=409, description="Deposit is closed")
     * )
     */
    $group->delete('/{id:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        $deposit = $request->getAttribute('deposit');
        if ($deposit->getClosed()) {
            return SlimUtils::renderErrorJSON($response, gettext('Cannot delete a closed deposit'), [], 409);
        }
        try {
            $deposit->delete();
        } catch (\UnexpectedValueException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 400);
        }
        return SlimUtils::renderSuccessJSON($response);
    })->add(DepositMiddleware::class);

    /**
     * @OA\Get(
     *     path="/deposits/{id}/pledges",
     *     summary="Get pledge items for a deposit (Finance role required)",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Pledge items associated with the deposit"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Finance role required")
     * )
     */
    $group->get('/{id:[0-9]+}/pledges', function (Request $request, Response $response, array $args): Response {
        $id = (int) $args['id'];
        $depositService = new DepositService();
        $result = $depositService->getDepositItemsByType($id, 'Pledge');
        return SlimUtils::renderJSON($response, $result);
    });

    /**
     * @OA\Get(
     *     path="/deposits/{id}/payments",
     *     summary="Get payment items for a deposit (Finance role required)",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Payment items associated with the deposit",
     *         @OA\JsonContent(type="array", @OA\Items(ref="#/components/schemas/DepositPaymentItem"))
     *     ),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Finance role required")
     * )
     */
    $group->get('/{id:[0-9]+}/payments', function (Request $request, Response $response, array $args): Response {
        $id = (int) $args['id'];
        $depositService = new DepositService();
        $result = $depositService->getDepositItemsByType($id, 'Payment');
        return SlimUtils::renderJSON($response, $result);
    });

    /**
     * @OA\Post(
     *     path="/deposits/{id}/payments",
     *     summary="Put payments that are on no deposit on this open deposit, all or none (Finance role required)",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\RequestBody(required=true,
     *         @OA\JsonContent(
     *             required={"groupKeys"},
     *             @OA\Property(property="groupKeys", type="array", @OA\Items(type="string"), description="Group keys of the payments to add")
     *         )
     *     ),
     *     @OA\Response(response=200, description="Payments added: {success: true, added: int}"),
     *     @OA\Response(response=400, description="The list is empty, or names a pledge or an imported payment"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Finance role required"),
     *     @OA\Response(response=404, description="Deposit or payment not found"),
     *     @OA\Response(response=409, description="The deposit is closed, or a payment is already on a deposit")
     * )
     */
    $group->post('/{id:[0-9]+}/payments', function (Request $request, Response $response, array $args): Response {
        $groupKeys = $request->getParsedBody()['groupKeys'] ?? null;
        if (!is_array($groupKeys) || array_any($groupKeys, static fn (mixed $key): bool => !is_string($key))) {
            return SlimUtils::renderErrorJSON($response, gettext('Choose at least one payment.'), [], 400);
        }
        try {
            $added = PledgeWriter::forCurrentUser()->addToDeposit((int) $request->getAttribute('deposit')->getId(), $groupKeys);
        } catch (\InvalidArgumentException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 404);
        } catch (\UnexpectedValueException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 400);
        } catch (\DomainException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 409);
        } catch (\Throwable $e) {
            return SlimUtils::renderErrorJSON($response, gettext('The payments were not added to the deposit.'), [], 500, $e, $request);
        }

        return SlimUtils::renderJSON($response, ['success' => true, 'added' => $added]);
    })->add(new CSRFMiddleware())
      ->add(DepositMiddleware::class);

    /**
     * @OA\Get(
     *     path="/deposits/open-count",
     *     summary="Get count of open (non-closed) deposits (Finance role required)",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Response(response=200, description="Open deposit count"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Finance role required")
     * )
     */
    $group->get('/open-count', function (Request $request, Response $response): Response {
        try {
            $openCount = (new DepositService())->getOpenDepositCount();
            $response->getBody()->write(json_encode(['count' => $openCount]));
            return $response
                ->withHeader('Content-Type', 'application/json')
                ->withStatus(200);
        } catch (\Throwable $e) {
            return SlimUtils::renderErrorJSON($response, gettext('Failed to get deposit count'), [], 500, $e, $request);
        }
    });
})->add(FinanceRoleAuthMiddleware::class);
