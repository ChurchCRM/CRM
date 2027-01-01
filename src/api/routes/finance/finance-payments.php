<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\Service\FinanceAuditService;
use ChurchCRM\Service\FinancialService;
use ChurchCRM\Service\PledgeCommitmentService;
use ChurchCRM\Service\GiverSearchService;
use ChurchCRM\Service\GivingAttributionService;
use ChurchCRM\Service\PledgeProgressService;
use ChurchCRM\Service\PledgeWriter;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\Middleware\InputSanitizationMiddleware;
use ChurchCRM\Slim\Middleware\Request\Auth\FinanceRoleAuthMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\CurrencyFormatter;
use ChurchCRM\Utils\FiscalYearUtils;
use ChurchCRM\Utils\InputUtils;
use Propel\Runtime\ActiveQuery\Criteria;
use Propel\Runtime\Exception\PropelException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;

/**
 * The rows the family and person giving lists return, filtered like the family list always was:
 * fyid > 0 one fiscal year, fyid = 0 every row, no fyid the user's ShowSince date.
 */
$listRows = static function (PledgeQuery $query, Request $request): array {
    $queryParams = $request->getQueryParams();
    $fyid = isset($queryParams['fyid']) ? (int) $queryParams['fyid'] : null;
    $user = AuthenticationManager::getCurrentUser();

    if ($fyid !== null && $fyid > 0) {
        $query->filterByFyId($fyid);
    } elseif ($fyid === null && !empty($user->getShowSince())) {
        $query->filterByDate($user->getShowSince(), Criteria::GREATER_EQUAL);
    }
    if (!$user->isShowPayments()) {
        $query->filterByPledgeOrPayment('Payment', Criteria::NOT_EQUAL);
    }
    if (!$user->isShowPledges()) {
        $query->filterByPledgeOrPayment('Pledge', Criteria::NOT_EQUAL);
    }

    $rows = [];
    foreach ($query->joinWithDonationFund()->leftJoinWithDonor()->find() as $row) {
        $rows[] = [
            'FormattedFY'             => $row->getFormattedFY(),
            'GroupKey'                => $row->getGroupKey(),
            'Amount'                  => $row->getAmount(),
            'Amount_formatted'        => CurrencyFormatter::format($row->getAmount()),
            'Nondeductible'           => $row->getNondeductible(),
            'Nondeductible_formatted' => CurrencyFormatter::format($row->getNondeductible()),
            'Schedule'                => $row->getSchedule(),
            'Method'                  => $row->getMethod(),
            'Comment'                 => InputUtils::escapeHTML($row->getComment() ?? ''),
            'PledgeOrPayment'         => $row->getPledgeOrPayment(),
            'Date'                    => $row->getDate('Y-m-d'),
            'DateLastEdited'          => $row->getDateLastEdited('Y-m-d'),
            'EditedBy'                => $row->getPerson() ? $row->getPerson()->getFullName() : '',
            'Fund'                    => $row->getDonationFund() ? $row->getDonationFund()->getName() : '',
            'FamilyId'                => $row->getFamId() === null ? null : (int) $row->getFamId(),
            'PersonId'                => $row->getPerId() === null ? null : (int) $row->getPerId(),
            'GivenBy'                 => $row->getDonor() ? $row->getDonor()->getFullName() : '',
        ];
    }

    return $rows;
};

$app->group('/payments', function (RouteCollectorProxy $group) use ($listRows): void {
    /**
     * @OA\Get(
     *     path="/payments/",
     *     summary="Get all payments (Finance role required)",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Response(response=200, description="Array of payment records",
     *         @OA\JsonContent(@OA\Property(property="payments", type="array", @OA\Items(ref="#/components/schemas/Payment")))
     *     ),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Finance role required")
     * )
     */
    $group->get('/', function (Request $request, Response $response, array $args): Response {
        $financialService = new FinancialService();

        return SlimUtils::renderJSON(
            $response,
            ['payments' => $financialService->getPayments()]
        );
    });

    /**
     * @OA\Post(
     *     path="/payments/",
     *     summary="Submit a new pledge or payment (Finance role required)",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\RequestBody(required=true,
     *         @OA\JsonContent(description="Pledge or payment fields (FamilyId, FundId, Amount, Date, DepositId, etc.)")
     *     ),
     *     @OA\Response(response=200, description="Created pledge or payment record",
     *         @OA\JsonContent(@OA\Property(property="payment", type="string", description="JSON-encoded group details: funds, totals and GroupKey. When the save commits but the group cannot be read back, the details hold only GroupKey: the gift is saved, so read it with GET /payments/pledges/{groupKey} rather than submitting it again."))
     *     ),
     *     @OA\Response(response=400, description="Validation error (type other than Pledge or Payment, fund, check number, date, or a deposit on a pledge)"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Finance role required"),
     *     @OA\Response(response=409, description="Deposit is closed"),
     *     @OA\Response(response=500, description="Database error")
     * )
     */
    $group->post('/', function (Request $request, Response $response, array $args): Response {
        $payment = (object) $request->getParsedBody();
        if (empty($payment->type) || !in_array($payment->type, ['Pledge', 'Payment'], true)) {
            return SlimUtils::renderErrorJSON($response, gettext("Type must be 'Pledge' or 'Payment'"), [], 400);
        }
        $financialService = new FinancialService();
        try {
            $groupPayment = $financialService->submitPledgeOrPayment($payment);
        } catch (\PDOException | PropelException $e) {
            return SlimUtils::renderErrorJSON($response, gettext('Failed to create pledge'), [], 500, $e, $request);
        } catch (\DomainException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 409);
        } catch (\Exception $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 400, $e, $request);
        }

        return SlimUtils::renderJSON($response, ['payment' => $groupPayment]);
    });

    /**
     * @OA\Get(
     *     path="/payments/family/{familyId}/list",
     *     summary="Get pledge and payment history for a family (Finance role required)",
     *     description="Results are filtered by fyid (fiscal year) when a positive value is provided. fyid=0 means All Time (no date filter at all). Omitting fyid entirely falls back to the current user's ShowSince date preference. ShowPayments/ShowPledges preferences always apply.",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="familyId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="fyid", in="query", required=false, description="Fiscal year ID to filter by; 0 for All Time (no filter); omit to fall back to the ShowSince preference", @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Pledge/payment rows for the family",
     *         @OA\JsonContent(@OA\Property(property="data", type="array", @OA\Items(
     *             @OA\Property(property="FormattedFY", type="string"),
     *             @OA\Property(property="Amount", type="number"),
     *             @OA\Property(property="Amount_formatted", type="string"),
     *             @OA\Property(property="Nondeductible", type="number"),
     *             @OA\Property(property="Nondeductible_formatted", type="string"),
     *             @OA\Property(property="PledgeOrPayment", type="string"),
     *             @OA\Property(property="Date", type="string", format="date"),
     *             @OA\Property(property="Fund", type="string"),
     *             @OA\Property(property="PersonId", type="integer", nullable=true),
     *             @OA\Property(property="GivenBy", type="string", description="Name of the person the row is credited to; empty for the family as a whole")
     *         )))
     *     ),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Finance role required")
     * )
     */
    $group->get('/family/{familyId:[0-9]+}/list', function (Request $request, Response $response, array $args) use ($listRows): Response {
        $query = PledgeQuery::create()->filterByFamId((int) $args['familyId']);

        return SlimUtils::renderJSON($response, ['data' => $listRows($query, $request)]);
    });

    /**
     * @OA\Get(
     *     path="/payments/person/{personId}/list",
     *     summary="Pledges and payments credited to a person (Finance role required)",
     *     description="Rows credited to the person, in whatever family they were recorded. Same fyid rules and row shape as /payments/family/{familyId}/list.",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="personId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="fyid", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Pledge/payment rows credited to the person"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Finance role required")
     * )
     */
    $group->get('/person/{personId:[0-9]+}/list', function (Request $request, Response $response, array $args) use ($listRows): Response {
        $query = PledgeQuery::create()->filterByPerId((int) $args['personId']);

        return SlimUtils::renderJSON($response, ['data' => $listRows($query, $request)]);
    });

    /**
     * @OA\Get(
     *     path="/payments/person/{personId}/pledges",
     *     summary="A person's own pledges for a fiscal year, with given and remaining (Finance role required)",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="personId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="fyid", in="query", required=false, description="Fiscal year; default the current one", @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="One line per fund",
     *         @OA\JsonContent(@OA\Property(property="pledges", type="array", @OA\Items(
     *             @OA\Property(property="fundId", type="integer"),
     *             @OA\Property(property="fund", type="string"),
     *             @OA\Property(property="pledged", type="number"),
     *             @OA\Property(property="given", type="number"),
     *             @OA\Property(property="remaining", type="number"),
     *             @OA\Property(property="groupKey", type="string")
     *         )))
     *     ),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Finance role required")
     * )
     */
    $group->get('/person/{personId:[0-9]+}/pledges', function (Request $request, Response $response, array $args): Response {
        $fyId = InputUtils::filterInt($request->getQueryParams()['fyid'] ?? 0) ?: FiscalYearUtils::getCurrentFiscalYearId();
        $rows = PledgeQuery::create()
            ->filterByPledgeOrPayment(Pledge::TYPE_PLEDGE)
            ->filterByPerId((int) $args['personId'])
            ->filterByFyId($fyId)
            ->leftJoinWithDonationFund()
            ->orderByFundId()
            ->orderById()
            ->find();
        $lines = array_map(static fn (array $line): array => [
            'fundId'    => $line['fundId'],
            'fund'      => (string) $line['pledges'][0]->getDonationFund()?->getName(),
            'pledged'   => round($line['pledged'], 2),
            'given'     => round($line['given'], 2),
            'remaining' => $line['remaining'],
            'groupKey'  => (string) $line['pledges'][0]->getGroupKey(),
        ], array_values((new PledgeProgressService())->progress($rows)));

        return SlimUtils::renderJSON($response, ['pledges' => $lines]);
    });

    /**
     * @OA\Get(
     *     path="/payments/givers/search/{query}",
     *     summary="Families (by name or envelope) and, when gifts can be credited to a person, people by name — or by envelope number when person envelopes are enabled — who could have given (Finance role required)",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="query", in="path", required=true, @OA\Schema(type="string")),
     *     @OA\Response(response=200, description="Families first, then people",
     *         @OA\JsonContent(@OA\Property(property="givers", type="array", @OA\Items(
     *             @OA\Property(property="type", type="string", enum={"family","person"}),
     *             @OA\Property(property="familyId", type="integer", nullable=true),
     *             @OA\Property(property="personId", type="integer", nullable=true),
     *             @OA\Property(property="text", type="string"),
     *             @OA\Property(property="envelopeMatch", type="boolean", description="Exact positive envelope-number match")
     *         )))
     *     )
     * )
     */
    $group->get('/givers/search/{query}', function (Request $request, Response $response, array $args): Response {
        return SlimUtils::renderJSON($response, ['givers' => (new GiverSearchService())->search((string) $args['query'])]);
    });

    /**
     * @OA\Get(
     *     path="/payments/person/{personId}/family-change",
     *     summary="This year's gifts credited to a person that are still with a family they left (Finance role required)",
     *     description="D11: payments this calendar year and the person's own pledges this fiscal year, per old family. Empty when the person has no family now.",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="personId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Old families with rows that can move",
     *         @OA\JsonContent(
     *             @OA\Property(property="currentFamily", type="object", nullable=true),
     *             @OA\Property(property="oldFamilies", type="array", @OA\Items(
     *                 @OA\Property(property="familyId", type="integer"),
     *                 @OA\Property(property="name", type="string"),
     *                 @OA\Property(property="rows", type="integer")
     *             ))
     *         )
     *     ),
     *     @OA\Response(response=404, description="Person not found")
     * )
     */
    $group->get('/person/{personId:[0-9]+}/family-change', function (Request $request, Response $response, array $args): Response {
        $person = PersonQuery::create()->findPk((int) $args['personId']);
        if ($person === null) {
            return SlimUtils::renderErrorJSON($response, gettext('Person not found'), [], 404);
        }
        $current = PledgeWriter::familyOf($person);
        $oldFamilies = [];
        if ($current !== null) {
            $attribution = GivingAttributionService::forCurrentUser();
            $oldIds = PledgeQuery::create()
                ->filterByPerId($person->getId())
                ->filterByFamId($current, Criteria::NOT_EQUAL)
                ->filterByFamId(null, Criteria::ISNOTNULL)
                ->select(['FamId'])
                ->distinct()
                ->find()
                ->getData();
            foreach (FamilyQuery::create()->filterById($oldIds)->orderByName()->find() as $old) {
                $rows = count($attribution->currentYearRowsInFamily($person, (int) $old->getId()));
                if ($rows > 0) {
                    $oldFamilies[] = ['familyId' => (int) $old->getId(), 'name' => $old->getName(), 'rows' => $rows];
                }
            }
        }

        return SlimUtils::renderJSON($response, [
            'currentFamily' => $current === null ? null : ['familyId' => $current, 'name' => $person->getFamily()->getName()],
            'oldFamilies'   => $oldFamilies,
        ]);
    });

    /**
     * @OA\Post(
     *     path="/payments/person/{personId}/family-change",
     *     summary="Move this year's gifts credited to a person from a family they left to their current family (Finance role required)",
     *     description="D11: payments this calendar year and the person's own pledges this fiscal year. Earlier years stay with the old family. Audited.",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="personId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\RequestBody(required=true, @OA\JsonContent(required={"fromFamilyId","toFamilyId"},
     *         @OA\Property(property="fromFamilyId", type="integer"),
     *         @OA\Property(property="toFamilyId", type="integer", description="The current family staff confirmed")
     *     )),
     *     @OA\Response(response=200, description="Rows moved", @OA\JsonContent(@OA\Property(property="moved", type="integer"))),
     *     @OA\Response(response=400, description="The person has no family, or fromFamilyId is their current family"),
     *     @OA\Response(response=403, description="Missing CSRF token on a session request"),
     *     @OA\Response(response=404, description="Person not found"),
     *     @OA\Response(response=409, description="The person is no longer in toFamilyId; nothing moved")
     * )
     */
    $group->post('/person/{personId:[0-9]+}/family-change', function (Request $request, Response $response, array $args): Response {
        $person = PersonQuery::create()->findPk((int) $args['personId']);
        if ($person === null) {
            return SlimUtils::renderErrorJSON($response, gettext('Person not found'), [], 404);
        }
        $body = (array) $request->getParsedBody();
        $fromFamilyId = (int) ($body['fromFamilyId'] ?? 0);
        $toFamilyId = (int) ($body['toFamilyId'] ?? 0);
        $current = PledgeWriter::familyOf($person);
        if ($current === null || $fromFamilyId <= 0 || $toFamilyId <= 0 || $fromFamilyId === $current) {
            return SlimUtils::renderErrorJSON($response, gettext('Choose a family the person has left.'), [], 400);
        }
        try {
            $moved = GivingAttributionService::forCurrentUser()->moveCurrentYearToNewFamily($person, $fromFamilyId, $toFamilyId);
        } catch (\UnexpectedValueException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 409);
        }

        return SlimUtils::renderJSON($response, ['moved' => $moved]);
    })->add(new CSRFMiddleware());

    /**
     * @OA\Get(
     *     path="/payments/pledge-installments",
     *     summary="Preview the number of pledge installments within a fiscal year",
     *     tags={"Finance"}, security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="schedule", in="query", required=true, @OA\Schema(type="string", enum={"Weekly","Monthly","Quarterly"})),
     *     @OA\Parameter(name="first", in="query", required=true, @OA\Schema(type="string", format="date")),
     *     @OA\Parameter(name="last", in="query", required=true, @OA\Schema(type="string", format="date")),
     *     @OA\Parameter(name="fyId", in="query", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Installment count", @OA\JsonContent(@OA\Property(property="count", type="integer"))),
     *     @OA\Response(response=400, description="Invalid schedule or dates"),
     *     @OA\Response(response=403, description="Finance role required")
     * )
     */
    $group->get('/pledge-installments', function (Request $request, Response $response): Response {
        $params = $request->getQueryParams();
        try {
            $count = PledgeCommitmentService::installmentCount(
                (string) ($params['schedule'] ?? ''), $params['first'] ?? null, $params['last'] ?? null, (int) ($params['fyId'] ?? 0)
            );

            return SlimUtils::renderJSON($response, ['count' => $count]);
        } catch (\UnexpectedValueException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 400);
        }
    });

    /**
     * @OA\Get(
     *     path="/payments/pledges/{groupKey}",
     *     summary="Get pledge/payment details by group key (Finance role required)",
     *     description="Returns all rows sharing the same GroupKey, including per-fund amounts and family information.",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(
     *         name="groupKey",
     *         in="path",
     *         required=true,
     *         description="The pledge group key (plg_GroupKey)",
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Pledge group details",
     *         @OA\JsonContent(
     *             @OA\Property(property="groupKey", type="string", example="abc123"),
     *             @OA\Property(property="familyId", type="integer", nullable=true, description="Family ID; 0 or null for anonymous donations", example=42),
     *             @OA\Property(property="familyName", type="string", description="Family display name; empty string for anonymous donations", example="Smith Family"),
     *             @OA\Property(property="date", type="string", format="date", example="2025-01-15"),
     *             @OA\Property(property="fyId", type="integer", example=29),
     *             @OA\Property(property="method", type="string", example="CHECK"),
     *             @OA\Property(property="checkNo", type="string", nullable=true, example="1234"),
     *             @OA\Property(property="transferReference", type="string", nullable=true, maxLength=255),
     *             @OA\Property(property="depositId", type="integer", nullable=true, example=5),
     *             @OA\Property(property="pledgeOrPayment", type="string", enum={"Pledge","Payment"}, example="Payment"),
     *             @OA\Property(property="schedule", type="string", nullable=true, example="Monthly"),
     *             @OA\Property(property="total", type="number", format="float", example=250.00),
     *             @OA\Property(property="total_formatted", type="string", example="$250.00"),
     *             @OA\Property(property="funds", type="array", @OA\Items(
     *                 @OA\Property(property="fundId", type="integer", example=1),
     *                 @OA\Property(property="fundName", type="string", example="General Fund"),
     *                 @OA\Property(property="amount", type="number", format="float", example=200.00),
     *                 @OA\Property(property="amount_formatted", type="string", example="$200.00"),
     *                 @OA\Property(property="nonDeductible", type="number", format="float", example=0.00),
     *                 @OA\Property(property="nonDeductible_formatted", type="string", example="$0.00"),
     *                 @OA\Property(property="comment", type="string", example="Annual pledge")
     *             ))
     *         )
     *     ),
     *     @OA\Response(response=400, description="Invalid group key"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Finance role required"),
     *     @OA\Response(response=404, description="Pledge group not found")
     * )
     */
    $group->get('/pledges/{groupKey}', function (Request $request, Response $response, array $args): Response {
        try {
            $groupKey = $args['groupKey'];
            if (empty($groupKey)) {
                return SlimUtils::renderErrorJSON($response, gettext('Group key is required'), [], 400);
            }
            $financialService = new FinancialService();
            $data = $financialService->getPledgesByGroupKey($groupKey);

            return SlimUtils::renderJSON($response, $data);
        } catch (\InvalidArgumentException) {
            return SlimUtils::renderErrorJSON($response, gettext('Pledge group not found'), [], 404);
        } catch (\Throwable $e) {
            return SlimUtils::renderErrorJSON($response, gettext('Failed to retrieve pledge'), [], 500, $e, $request);
        }
    });

    /**
     * @OA\Get(
     *     path="/payments/pledges/{groupKey}/history",
     *     summary="Changes to a pledge or payment group, oldest first (Finance role required)",
     *     description="Read from the append-only finance audit log. A deleted group keeps its history.",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="groupKey", in="path", required=true, @OA\Schema(type="string")),
     *     @OA\Response(response=200, description="History entries",
     *         @OA\JsonContent(@OA\Property(property="history", type="array", @OA\Items(
     *             @OA\Property(property="date", type="string", format="date-time"),
     *             @OA\Property(property="actor", type="object",
     *                 @OA\Property(property="id", type="integer"),
     *                 @OA\Property(property="name", type="string")
     *             ),
     *             @OA\Property(property="action", type="string", example="pledge.update"),
     *             @OA\Property(property="before", type="array", nullable=true, @OA\Items(type="object")),
     *             @OA\Property(property="after", type="array", nullable=true, @OA\Items(type="object"))
     *         )))
     *     ),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Finance role required"),
     *     @OA\Response(response=404, description="No history for this group")
     * )
     */
    $group->get('/pledges/{groupKey}/history', function (Request $request, Response $response, array $args): Response {
        $history = (new FinanceAuditService())->history(FinanceAuditService::ENTITY_PLEDGE_GROUP, (string) $args['groupKey']);
        if ($history === []) {
            return SlimUtils::renderErrorJSON($response, gettext('No history for this pledge or payment'), [], 404);
        }

        return SlimUtils::renderJSON($response, ['history' => $history]);
    });

    /**
     * @OA\Post(
     *     path="/payments/pledges",
     *     summary="Create a new pledge or multi-fund payment (Finance role required)",
     *     description="Creates one or more pledge_plg rows sharing a single GroupKey. amountBasis defaults to total for compatibility. For installment pledges, supply amountBasis=installment, schedule (Weekly/Monthly/Quarterly), firstInstallment and lastInstallment (ISO dates within FYID); FundSplit amounts are per installment and stored as full commitments. Set `type` to 'Pledge' or 'Payment'.",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"Date","FYID","type","FundSplit","iMethod"},
     *             @OA\Property(property="FamilyID", type="integer", nullable=true, description="Family ID — omit or pass null for anonymous/cash donations with no associated family", example=42),
     *             @OA\Property(property="PersonID", type="integer", nullable=true, description="Person the gift is credited to; their family is used. Send null to credit the family as a whole (or no one). Omit to keep each row's person on an edit, and to credit only the family on a new gift.", example=12),
     *             @OA\Property(property="Date", type="string", format="date", description="Pledge/payment date", example="2025-01-15"),
     *             @OA\Property(property="FYID", type="integer", description="Fiscal year ID", example=29),
     *             @OA\Property(property="type", type="string", enum={"Pledge","Payment"}, description="Record type", example="Payment"),
     *             @OA\Property(property="transferReference", type="string", nullable=true, maxLength=255),
     *             @OA\Property(property="iMethod", type="string", enum={"CHECK","CASH","CREDITCARD","BANKDRAFT","TRANSFER","NONCASH"}, description="Payment method. NONCASH is a gift in kind: one fund, and its Comment says what was given", example="CHECK"),
     *             @OA\Property(property="iCheckNo", type="string", nullable=true, description="Check number (conditionally required when iMethod=CHECK; see bRequireCheckNumber system setting)", example="1234"),
     *             @OA\Property(property="DepositID", type="integer", nullable=true, description="Deposit slip ID (for Payments)", example=5),
     *             @OA\Property(property="schedule", type="string", nullable=true, description="Payment schedule (for Pledges)", example="Monthly"),
     *             @OA\Property(property="tScanString", type="string", nullable=true, description="Scanned check MICR string", example=""),
     *             @OA\Property(property="FundSplit", type="string", description="JSON-encoded array of fund allocations",
     *                 example="[{""FundID"":1,""Amount"":200.00,""NonDeductible"":0,""Comment"":""General""},{""FundID"":2,""Amount"":50.00,""NonDeductible"":0,""Comment"":""""}]"
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Created pledge/payment group key and details",
     *         @OA\JsonContent(
     *             @OA\Property(property="groupKey", type="string", example="abc123"),
     *             @OA\Property(property="payment", type="object", description="Pledge details object. When the save commits but the group cannot be read back, the details hold only GroupKey: the gift is saved, so read it with GET /payments/pledges/{groupKey} rather than submitting it again.")
     *         )
     *     ),
     *     @OA\Response(response=400, description="Validation error (invalid date, fund, check number, etc.)"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Finance role required"),
     *     @OA\Response(response=409, description="Deposit is closed"),
     *     @OA\Response(response=500, description="Database error")
     * )
     */
    $group->post('/pledges', function (Request $request, Response $response, array $args): Response {
        try {
            $body = $request->getParsedBody() ?? [];
            $payment = (object) $body;

            // Validate required fields
            if (empty($payment->Date)) {
                return SlimUtils::renderErrorJSON($response, gettext('Date is required'), [], 400);
            }
            if (empty($payment->type) || !in_array($payment->type, ['Pledge', 'Payment'], true)) {
                return SlimUtils::renderErrorJSON($response, gettext("Type must be 'Pledge' or 'Payment'"), [], 400);
            }
            if (empty($payment->FundSplit)) {
                return SlimUtils::renderErrorJSON($response, gettext('At least one fund allocation is required'), [], 400);
            }

            $financialService = new FinancialService();
            $groupPayment = $financialService->submitPledgeOrPayment($payment);
        } catch (\PDOException | PropelException $e) {
            return SlimUtils::renderErrorJSON($response, gettext('Failed to create pledge'), [], 500, $e, $request);
        } catch (\DomainException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 409);
        } catch (\Exception $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 400, $e, $request);
        } catch (\Throwable $e) {
            return SlimUtils::renderErrorJSON($response, gettext('Failed to create pledge'), [], 500, $e, $request);
        }
        try {
            $paymentObj = json_decode($groupPayment, true, 512);
        } catch (\JsonException $e) {
            return SlimUtils::renderErrorJSON($response, gettext('Failed to decode payment request'), [], 500, $e, $request);
        }
        return SlimUtils::renderJSON($response, [
            'groupKey' => $paymentObj['GroupKey'] ?? '',
            'payment'  => $paymentObj,
        ]);
    });

    /**
     * @OA\Put(
     *     path="/payments/{groupKey}",
     *     summary="Update an existing pledge or payment group (Finance role required)",
     *     description="Replaces the fund rows for the given GroupKey with the submitted FundSplit. Supports the same multi-fund split fields as POST /payments/pledges.",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(
     *         name="groupKey",
     *         in="path",
     *         required=true,
     *         description="The pledge group key (plg_GroupKey)",
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"Date","FYID","type","FundSplit","iMethod"},
     *             @OA\Property(property="FamilyID", type="integer", nullable=true, description="Family ID — omit or pass null for anonymous/cash donations with no associated family", example=42),
     *             @OA\Property(property="PersonID", type="integer", nullable=true, description="Person the gift is credited to; their family is used. Send null to credit the family as a whole (or no one). Omit to keep each row's person on an edit, and to credit only the family on a new gift.", example=12),
     *             @OA\Property(property="Date", type="string", format="date", description="Pledge/payment date", example="2025-01-15"),
     *             @OA\Property(property="FYID", type="integer", description="Fiscal year ID", example=29),
     *             @OA\Property(property="type", type="string", enum={"Pledge","Payment"}, description="Record type", example="Payment"),
     *             @OA\Property(property="transferReference", type="string", nullable=true, maxLength=255),
     *             @OA\Property(property="iMethod", type="string", enum={"CHECK","CASH","CREDITCARD","BANKDRAFT","TRANSFER","NONCASH"}, description="Payment method. NONCASH is a gift in kind: one fund, and its Comment says what was given", example="CHECK"),
     *             @OA\Property(property="FundSplit", type="string", description="JSON-encoded array of fund allocations")
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Updated pledge/payment group key and details",
     *         @OA\JsonContent(
     *             @OA\Property(property="groupKey", type="string", example="abc123"),
     *             @OA\Property(property="payment", type="object", description="Pledge details object. When the save commits but the group cannot be read back, the details hold only GroupKey: the gift is saved, so read it with GET /payments/pledges/{groupKey} rather than submitting it again.")
     *         )
     *     ),
     *     @OA\Response(response=400, description="Validation error (invalid date, fund, check number, etc.)"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Finance role required"),
     *     @OA\Response(response=404, description="Pledge group not found"),
     *     @OA\Response(response=409, description="The payment's deposit or the deposit it would move to is closed")
     * )
     */
    $group->put('/{groupKey}', function (Request $request, Response $response, array $args): Response {
        try {
            $groupKey = $args['groupKey'] ?? '';
            if ($groupKey === '') {
                return SlimUtils::renderErrorJSON($response, gettext('Group key is required'), [], 400);
            }

            $body = $request->getParsedBody() ?? [];
            $payment = (object) $body;

            if (empty($payment->Date)) {
                return SlimUtils::renderErrorJSON($response, gettext('Date is required'), [], 400);
            }
            if (empty($payment->type) || !in_array($payment->type, ['Pledge', 'Payment'], true)) {
                return SlimUtils::renderErrorJSON($response, gettext("Type must be 'Pledge' or 'Payment'"), [], 400);
            }
            if (empty($payment->FundSplit)) {
                return SlimUtils::renderErrorJSON($response, gettext('At least one fund allocation is required'), [], 400);
            }

            $financialService = new FinancialService();
            $groupPayment = $financialService->updatePledgeOrPayment($payment, $groupKey);
        } catch (\InvalidArgumentException) {
            return SlimUtils::renderErrorJSON($response, gettext('Pledge group not found'), [], 404);
        } catch (\JsonException $e) {
            return SlimUtils::renderErrorJSON($response, gettext('Invalid payment data'), [], 400, $e, $request);
        } catch (\DomainException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 409);
        } catch (\Exception $e) {
            if ($e instanceof \PDOException
                || $e instanceof \Propel\Runtime\Exception\PropelException) {
                return SlimUtils::renderErrorJSON(
                    $response, gettext('Failed to update pledge'), [], 500, $e, $request
                );
            }
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 400, $e, $request);
        } catch (\Throwable $e) {
            return SlimUtils::renderErrorJSON($response, gettext('Failed to update pledge'), [], 500, $e, $request);
        }
        try {
            $paymentObj = json_decode($groupPayment, true, 512);
        } catch (\JsonException $e) {
            return SlimUtils::renderErrorJSON($response, gettext('Failed to decode payment request'), [], 500, $e, $request);
        }

        return SlimUtils::renderJSON($response, [
            'groupKey' => $paymentObj['GroupKey'] ?? $groupKey,
            'payment'  => $paymentObj,
        ]);
    });

    /**
     * @OA\Post(
     *     path="/payments/{groupKey}/problem/clear",
     *     summary="Clear a payment's problem flag on every fund row, with a note on what was checked (Finance role required)",
     *     description="The flag no longer keeps the payment off giving statements, the statement CSV and the Member Portal. It changes no amount, so a payment on a closed deposit clears too. Recorded in the payment's finance history.",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="groupKey", in="path", required=true, description="The payment group key (plg_GroupKey)", @OA\Schema(type="string")),
     *     @OA\RequestBody(required=true,
     *         @OA\JsonContent(
     *             required={"note"},
     *             @OA\Property(property="note", type="string", maxLength=200, description="What was checked", example="Matched the bank statement")
     *         )
     *     ),
     *     @OA\Response(response=200, description="The payment after the change", @OA\JsonContent(type="object")),
     *     @OA\Response(response=400, description="The note is missing, blank or longer than 200 characters"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Finance role required, or a missing CSRF token on a session request"),
     *     @OA\Response(response=404, description="Payment not found"),
     *     @OA\Response(response=409, description="The payment is not flagged as a problem")
     * )
     */
    $group->post('/{groupKey}/problem/clear', function (Request $request, Response $response, array $args): Response {
        $groupKey = (string) $args['groupKey'];
        try {
            PledgeWriter::forCurrentUser()->clearProblem($groupKey, (string) (((array) $request->getParsedBody())['note'] ?? ''));
        } catch (\InvalidArgumentException) {
            return SlimUtils::renderErrorJSON($response, gettext('Payment not found'), [], 404);
        } catch (\DomainException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 409);
        } catch (\UnexpectedValueException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 400);
        }

        return SlimUtils::renderJSON($response, (new FinancialService())->getPledgesByGroupKey($groupKey));
    })->add(new InputSanitizationMiddleware(['note' => 'text']))
      ->add(new CSRFMiddleware());

    /**
     * @OA\Patch(
     *     path="/payments/{groupKey}/attribution",
     *     summary="Change who a pledge or payment group is credited to (Finance role required)",
     *     description="Every row of the group is re-credited in place and the change is kept in the finance audit log. A personId credits that person and their family; a familyId alone credits the family as a whole; neither is anonymous.",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="groupKey", in="path", required=true, @OA\Schema(type="string")),
     *     @OA\RequestBody(required=true,
     *         @OA\JsonContent(
     *             @OA\Property(property="personId", type="integer", nullable=true, example=12),
     *             @OA\Property(property="familyId", type="integer", nullable=true, example=4, description="Must be the person's family when both are sent")
     *         )
     *     ),
     *     @OA\Response(response=200, description="The group after the change"),
     *     @OA\Response(response=400, description="Unknown person or family, or they disagree"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Finance role required"),
     *     @OA\Response(response=404, description="Pledge group not found")
     * )
     */
    $group->patch('/{groupKey}/attribution', function (Request $request, Response $response, array $args): Response {
        $body = (array) ($request->getParsedBody() ?? []);
        $personId = empty($body['personId']) ? null : (int) $body['personId'];
        $familyId = empty($body['familyId']) ? null : (int) $body['familyId'];
        try {
            GivingAttributionService::forCurrentUser()->reattribute((string) $args['groupKey'], $personId, $familyId);

            return SlimUtils::renderJSON($response, (new FinancialService())->getPledgesByGroupKey((string) $args['groupKey']));
        } catch (\InvalidArgumentException) {
            return SlimUtils::renderErrorJSON($response, gettext('Pledge group not found'), [], 404);
        } catch (\UnexpectedValueException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 400);
        }
    });

    /**
     * @OA\Delete(
     *     path="/payments/{groupKey}",
     *     summary="Delete a payment by group key (Finance role required)",
     *     description="Deletes the pledge or payment group and all associated fund allocations.",
     *     tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(
     *         name="groupKey",
     *         in="path",
     *         required=true,
     *         description="The pledge group key (plg_GroupKey)",
     *         @OA\Schema(type="string")
     *     ),
     *     @OA\Response(response=200, description="Pledge group deleted successfully"),
     *     @OA\Response(response=400, description="Invalid or missing group key"),
     *     @OA\Response(response=401, description="Unauthorized"),
     *     @OA\Response(response=403, description="Finance role required"),
     *     @OA\Response(response=404, description="Pledge group not found"),
     *     @OA\Response(response=409, description="Deposit is closed")
     * )
     */
    $group->delete('/{groupKey}', function (Request $request, Response $response, array $args): Response {
        try {
            $groupKey = $args['groupKey'] ?? '';
            if ($groupKey === '') {
                return SlimUtils::renderErrorJSON($response, gettext('Group key is required'), [], 400);
            }
            $financialService = new FinancialService();
            $financialService->deletePledgeGroup($groupKey);

            return SlimUtils::renderSuccessJSON($response);
        } catch (\InvalidArgumentException) {
            return SlimUtils::renderErrorJSON($response, gettext('Pledge group not found'), [], 404);
        } catch (\DomainException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 409);
        } catch (\UnexpectedValueException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 400);
        } catch (\Throwable $e) {
            return SlimUtils::renderErrorJSON($response, gettext('Failed to delete pledge'), [], 500, $e, $request);
        }
    });
})->add(FinanceRoleAuthMiddleware::class);
