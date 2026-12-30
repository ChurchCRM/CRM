<?php

use ChurchCRM\Exceptions\ExpenseValidationException;
use ChurchCRM\model\ChurchCRM\Expense;
use ChurchCRM\Service\ExpenseService;
use ChurchCRM\Service\FinanceAuditService;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\Middleware\Request\Auth\FinanceRoleAuthMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\CurrencyFormatter;
use OpenApi\Annotations as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;

/**
 * @OA\Schema(
 *     schema="ExpenseFields", type="object", required={"payee","date","amount","categoryId","fundId"},
 *     @OA\Property(property="payee", type="string", maxLength=100, example="Utility company"),
 *     @OA\Property(property="date", type="string", format="date", example="2026-12-22"),
 *     @OA\Property(property="amount", type="string", description="Decimal amount with up to two places", example="42.50"),
 *     @OA\Property(property="categoryId", type="integer", example=3),
 *     @OA\Property(property="fundId", type="integer", example=1),
 *     @OA\Property(property="description", type="string", maxLength=255, example="December utilities"),
 *     @OA\Property(property="method", type="string", nullable=true, enum={"CHECK","CASH","TRANSFER","CREDITCARD","OTHER"}),
 *     @OA\Property(property="reference", type="string", maxLength=100, nullable=true, example="Check 204")
 * )
 * @OA\Schema(
 *     schema="Expense", allOf={
 *         @OA\Schema(ref="#/components/schemas/ExpenseFields"),
 *         @OA\Schema(type="object",
 *             @OA\Property(property="id", type="integer", example=12),
 *             @OA\Property(property="version", type="integer", example=1),
 *             @OA\Property(property="status", type="string", enum={"paid","cancelled"}),
 *             @OA\Property(property="paidDate", type="string", format="date"),
 *             @OA\Property(property="amount_formatted", type="string"),
 *             @OA\Property(property="category", type="string"),
 *             @OA\Property(property="fund", type="string", nullable=true)
 *         )
 *     }
 * )
 */
function financeExpensePayload(Expense $expense): array
{
    return ExpenseService::snapshot($expense) + [
        'id' => $expense->getId(),
        'version' => $expense->getVersion(),
        'category' => $expense->getExpenseCategory()->getName(),
        'fund' => $expense->getDonationFund()?->getName(),
        'amount_formatted' => CurrencyFormatter::format($expense->getAmount()),
    ];
}

$app->group('/expenses', function (RouteCollectorProxy $group): void {
    /**
     * @OA\Get(path="/expenses", operationId="listExpenses", summary="List recorded expenses", tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="from", in="query", description="First expense date, inclusive", @OA\Schema(type="string", format="date")),
     *     @OA\Parameter(name="to", in="query", description="Last expense date, inclusive", @OA\Schema(type="string", format="date")),
     *     @OA\Parameter(name="categoryId", in="query", description="Expense category ID", @OA\Schema(type="integer")),
     *     @OA\Parameter(name="fundId", in="query", description="Donation fund ID", @OA\Schema(type="integer")),
     *     @OA\Parameter(name="status", in="query", description="Expense status", @OA\Schema(type="string", enum={"paid","cancelled"})),
     *     @OA\Parameter(name="q", in="query", description="Text in payee, description or reference", @OA\Schema(type="string")),
     *     @OA\Response(response=200, description="Matching expenses and the total for paid rows",
     *         @OA\JsonContent(type="object",
     *             @OA\Property(property="expenses", type="array", @OA\Items(ref="#/components/schemas/Expense")),
     *             @OA\Property(property="total", type="string", example="42.50"),
     *             @OA\Property(property="total_formatted", type="string")
     *         )
     *     ),
     *     @OA\Response(response=401, description="Sign-in required"),
     *     @OA\Response(response=403, description="Finance permission required")
     * )
     */
    $group->get('', function (Request $request, Response $response): Response {
        $list = (new ExpenseService())->listing($request->getQueryParams());
        return SlimUtils::renderJSON($response, [
            'expenses' => array_map(financeExpensePayload(...), $list['expenses']),
            'total' => $list['total'],
            'total_formatted' => CurrencyFormatter::format($list['total']),
        ]);
    });

    /**
     * @OA\Post(path="/expenses", operationId="createExpense", summary="Record a paid expense", tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\RequestBody(required=true, @OA\JsonContent(ref="#/components/schemas/ExpenseFields")),
     *     @OA\Response(response=201, description="Expense recorded", @OA\JsonContent(ref="#/components/schemas/Expense")),
     *     @OA\Response(response=400, description="Invalid input; errors are keyed by field"),
     *     @OA\Response(response=401, description="Sign-in required"),
     *     @OA\Response(response=403, description="Finance permission required")
     * )
     */
    $group->post('', function (Request $request, Response $response): Response {
        return writeFinanceExpense($request, $response, null, false);
    });

    /**
     * @OA\Get(path="/expenses/{id}", operationId="getExpense", summary="Get an expense and its history", tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, description="Expense ID", @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Expense with oldest-first change history",
     *         @OA\JsonContent(allOf={
     *             @OA\Schema(ref="#/components/schemas/Expense"),
     *             @OA\Schema(type="object", @OA\Property(property="history", type="array", @OA\Items(type="object")))
     *         })
     *     ),
     *     @OA\Response(response=401, description="Sign-in required"),
     *     @OA\Response(response=403, description="Finance permission required"),
     *     @OA\Response(response=404, description="Expense not found")
     * )
     */
    $group->get('/{id:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        $service = new ExpenseService();
        $id = (int) $args['id'];
        try {
            $expense = $service->find($id);
        } catch (OutOfBoundsException $e) {
            return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 404);
        }
        return SlimUtils::renderJSON($response, financeExpensePayload($expense) + ['history' => $service->history($id)]);
    });

    /**
     * @OA\Put(path="/expenses/{id}", operationId="updateExpense", summary="Correct a paid expense", tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, description="Expense ID", @OA\Schema(type="integer")),
     *     @OA\RequestBody(required=true, @OA\JsonContent(allOf={
     *         @OA\Schema(ref="#/components/schemas/ExpenseFields"),
     *         @OA\Schema(type="object", required={"version"}, @OA\Property(property="version", type="integer", example=1))
     *     })),
     *     @OA\Response(response=200, description="Expense updated", @OA\JsonContent(ref="#/components/schemas/Expense")),
     *     @OA\Response(response=400, description="Invalid input; errors are keyed by field"),
     *     @OA\Response(response=401, description="Sign-in required"),
     *     @OA\Response(response=403, description="Finance permission required"),
     *     @OA\Response(response=404, description="Expense not found"),
     *     @OA\Response(response=409, description="The version changed or the expense was canceled")
     * )
     */
    $group->put('/{id:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        return writeFinanceExpense($request, $response, (int) $args['id'], false);
    });

    /**
     * @OA\Post(path="/expenses/{id}/actions", operationId="cancelExpense", summary="Cancel a paid expense", tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, description="Expense ID", @OA\Schema(type="integer")),
     *     @OA\RequestBody(required=true, @OA\JsonContent(type="object", required={"action","version","reason"},
     *         @OA\Property(property="action", type="string", enum={"cancel"}),
     *         @OA\Property(property="version", type="integer", example=2),
     *         @OA\Property(property="reason", type="string", maxLength=255, example="Entered twice")
     *     )),
     *     @OA\Response(response=200, description="Expense canceled and retained", @OA\JsonContent(ref="#/components/schemas/Expense")),
     *     @OA\Response(response=400, description="Invalid action or missing reason"),
     *     @OA\Response(response=401, description="Sign-in required"),
     *     @OA\Response(response=403, description="Finance permission required"),
     *     @OA\Response(response=404, description="Expense not found"),
     *     @OA\Response(response=409, description="The version changed or the expense was already canceled")
     * )
     */
    $group->post('/{id:[0-9]+}/actions', function (Request $request, Response $response, array $args): Response {
        $body = (array) $request->getParsedBody();
        if (($body['action'] ?? null) !== 'cancel') {
            return SlimUtils::renderErrorJSON($response, gettext('Invalid request.'), [], 400);
        }
        return writeFinanceExpense($request, $response, (int) $args['id'], true);
    });
})->add(new CSRFMiddleware())->add(FinanceRoleAuthMiddleware::class);

function writeFinanceExpense(Request $request, Response $response, ?int $id, bool $cancel): Response
{
    $data = (array) $request->getParsedBody();
    $service = new ExpenseService();
    $actorId = FinanceAuditService::currentActorId();
    try {
        $expense = $cancel ? $service->cancel($id, $data, $actorId) : $service->save($id, $data, $actorId);
    } catch (ExpenseValidationException $e) {
        return SlimUtils::renderErrorJSON($response, $e->getMessage(), ['errors' => $e->errors], 400);
    } catch (OutOfBoundsException $e) {
        return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 404);
    } catch (DomainException $e) {
        return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 409);
    }
    return SlimUtils::renderJSON($response, financeExpensePayload($expense), $id === null ? 201 : 200);
}
