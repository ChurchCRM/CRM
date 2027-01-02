<?php

use ChurchCRM\Exceptions\ExpenseValidationException;
use ChurchCRM\model\ChurchCRM\Expense;
use ChurchCRM\model\ChurchCRM\ExpenseReceipt;
use ChurchCRM\Service\ExpenseReceiptService;
use ChurchCRM\Service\ExpenseService;
use ChurchCRM\Service\FinanceAuditService;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\Middleware\Request\Auth\FinanceRoleAuthMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\CurrencyFormatter;
use OpenApi\Annotations as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface;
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
 *     schema="ExpenseRequestFields", type="object", required={"personId","date","amount","categoryId","description"},
 *     description="A request from a person who paid for the church. It waits for Finance, and is paid later.",
 *     @OA\Property(property="personId", type="integer", description="The requester. Set once, when the request is created", example=42),
 *     @OA\Property(property="date", type="string", format="date", example="2026-12-22"),
 *     @OA\Property(property="amount", type="string", example="42.50"),
 *     @OA\Property(property="categoryId", type="integer", example=3),
 *     @OA\Property(property="fundId", type="integer", nullable=true, description="The category's default fund when left out"),
 *     @OA\Property(property="description", type="string", maxLength=255, example="Snacks for the youth group"),
 *     @OA\Property(property="payTo", type="string", maxLength=255, nullable=true, description="How to pay the requester", example="Check by mail")
 * )
 * @OA\Schema(
 *     schema="Expense", allOf={
 *         @OA\Schema(ref="#/components/schemas/ExpenseFields"),
 *         @OA\Schema(type="object",
 *             @OA\Property(property="id", type="integer", example=12),
 *             @OA\Property(property="version", type="integer", example=1),
 *             @OA\Property(property="status", type="string", enum={"finance_review","returned","approved","paid","declined","cancelled"}),
 *             @OA\Property(property="paidDate", type="string", format="date", nullable=true),
 *             @OA\Property(property="personId", type="integer", nullable=true, description="The requester; null for a bill"),
 *             @OA\Property(property="payTo", type="string", nullable=true),
 *             @OA\Property(property="amount_formatted", type="string"),
 *             @OA\Property(property="category", type="string"),
 *             @OA\Property(property="fund", type="string", nullable=true)
 *         )
 *     }
 * )
 * @OA\Schema(
 *     schema="ExpenseReceipt", type="object",
 *     @OA\Property(property="id", type="integer", example=7),
 *     @OA\Property(property="name", type="string", example="hardware-store.jpg"),
 *     @OA\Property(property="type", type="string", enum={"image/jpeg","image/png","image/webp","application/pdf"}),
 *     @OA\Property(property="size", type="integer", description="Bytes", example=284113)
 * )
 */
function financeReceiptPayload(ExpenseReceipt $receipt): array
{
    return [
        'id' => $receipt->getId(),
        'name' => $receipt->getName(),
        'type' => $receipt->getType(),
        'size' => $receipt->getSize(),
    ];
}

/**
 * Turns the receipt service's refusals into API errors.
 */
function financeReceiptResult(Response $response, callable $action): Response
{
    try {
        return $action();
    } catch (ExpenseValidationException $e) {
        return SlimUtils::renderErrorJSON($response, $e->errors['receipts'] ?? $e->getMessage(), ['errors' => $e->errors], 400);
    } catch (OutOfBoundsException $e) {
        return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 404);
    } catch (DomainException $e) {
        return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 409);
    }
}

function financeExpensePayload(Expense $expense): array
{
    return ExpenseService::snapshot($expense) + [
        'id' => $expense->getId(),
        'version' => $expense->getVersion(),
        'payTo' => $expense->getPayTo(),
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
     *     @OA\Parameter(name="status", in="query", description="Expense status", @OA\Schema(type="string", enum={"finance_review","returned","approved","paid","declined","cancelled"})),
     *     @OA\Parameter(name="q", in="query", description="Text in payee, description or reference", @OA\Schema(type="string")),
     *     @OA\Parameter(name="noReceipt", in="query", description="1 to list only expenses without a receipt", @OA\Schema(type="string", enum={"1"})),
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
     * @OA\Post(path="/expenses", operationId="createExpense", summary="Record a paid expense, or enter a request to pay someone back", tags={"Finance"},
     *     description="A body with a personId is a request and starts in Finance review. Without one it is a bill the church already paid.",
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\RequestBody(required=true, @OA\JsonContent(oneOf={
     *         @OA\Schema(ref="#/components/schemas/ExpenseFields"),
     *         @OA\Schema(ref="#/components/schemas/ExpenseRequestFields")
     *     })),
     *     @OA\Response(response=201, description="Expense recorded", @OA\JsonContent(ref="#/components/schemas/Expense")),
     *     @OA\Response(response=400, description="Invalid input; errors are keyed by field"),
     *     @OA\Response(response=401, description="Sign-in required"),
     *     @OA\Response(response=403, description="Finance permission required")
     * )
     */
    $group->post('', function (Request $request, Response $response): Response {
        return writeFinanceExpense($request, $response, null);
    });

    /**
     * @OA\Get(path="/expenses/{id}", operationId="getExpense", summary="Get an expense and its history", tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, description="Expense ID", @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Expense with its receipts and oldest-first change history",
     *         @OA\JsonContent(allOf={
     *             @OA\Schema(ref="#/components/schemas/Expense"),
     *             @OA\Schema(type="object",
     *                 @OA\Property(property="receipts", type="array", @OA\Items(ref="#/components/schemas/ExpenseReceipt")),
     *                 @OA\Property(property="history", type="array", @OA\Items(type="object"))
     *             )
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
        return SlimUtils::renderJSON($response, financeExpensePayload($expense) + [
            'receipts' => array_map(financeReceiptPayload(...), (new ExpenseReceiptService())->all($id)),
            'history' => $service->history($id),
        ]);
    });

    /**
     * @OA\Put(path="/expenses/{id}", operationId="updateExpense", summary="Correct a paid bill or a request", tags={"Finance"},
     *     description="A bill takes every field. A request in Finance review changes only its categoryId and fundId. A returned request takes the request fields and is sent for review again. Any other status answers 409.",
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, description="Expense ID", @OA\Schema(type="integer")),
     *     @OA\RequestBody(required=true, @OA\JsonContent(allOf={
     *         @OA\Schema(oneOf={
     *             @OA\Schema(ref="#/components/schemas/ExpenseFields"),
     *             @OA\Schema(ref="#/components/schemas/ExpenseRequestFields")
     *         }),
     *         @OA\Schema(type="object", required={"version"}, @OA\Property(property="version", type="integer", example=1))
     *     })),
     *     @OA\Response(response=200, description="Expense updated", @OA\JsonContent(ref="#/components/schemas/Expense")),
     *     @OA\Response(response=400, description="Invalid input; errors are keyed by field"),
     *     @OA\Response(response=401, description="Sign-in required"),
     *     @OA\Response(response=403, description="Finance permission required"),
     *     @OA\Response(response=404, description="Expense not found"),
     *     @OA\Response(response=409, description="The version changed, or the status does not allow the change")
     * )
     */
    $group->put('/{id:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        return writeFinanceExpense($request, $response, (int) $args['id']);
    });

    /**
     * @OA\Post(path="/expenses/{id}/actions", operationId="actOnExpense", summary="Decide a request, record or undo its payment, or cancel an expense", tags={"Finance"},
     *     description="approve needs a fund. return, decline, unpay and cancel need a reason. pay needs the payment. Nobody approves, returns or declines their own request unless bExpenseAllowSelfApproval is on.",
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, description="Expense ID", @OA\Schema(type="integer")),
     *     @OA\RequestBody(required=true, @OA\JsonContent(type="object", required={"action","version"},
     *         @OA\Property(property="action", type="string", enum={"approve","return","decline","pay","unpay","cancel"}),
     *         @OA\Property(property="version", type="integer", example=2),
     *         @OA\Property(property="reason", type="string", maxLength=255, example="Entered twice"),
     *         @OA\Property(property="fundId", type="integer", description="With approve; the request's own fund when left out"),
     *         @OA\Property(property="payment", type="object", required={"date","method"},
     *             @OA\Property(property="date", type="string", format="date", example="2026-12-30"),
     *             @OA\Property(property="method", type="string", enum={"CHECK","CASH","TRANSFER","CREDITCARD","OTHER"}),
     *             @OA\Property(property="reference", type="string", maxLength=100, nullable=true, example="Check 204")
     *         )
     *     )),
     *     @OA\Response(response=200, description="The expense in its new status", @OA\JsonContent(ref="#/components/schemas/Expense")),
     *     @OA\Response(response=400, description="Invalid action, or a missing reason, fund or payment field; errors are keyed by field"),
     *     @OA\Response(response=401, description="Sign-in required"),
     *     @OA\Response(response=403, description="Finance permission required"),
     *     @OA\Response(response=404, description="Expense not found"),
     *     @OA\Response(response=409, description="The version changed, the status does not allow the action, or the request is the actor's own")
     * )
     */
    $group->post('/{id:[0-9]+}/actions', function (Request $request, Response $response, array $args): Response {
        $action = ((array) $request->getParsedBody())['action'] ?? null;
        return writeFinanceExpense($request, $response, (int) $args['id'], is_string($action) ? $action : '');
    });
})->add(new CSRFMiddleware())->add(FinanceRoleAuthMiddleware::class);

$app->group('/expenses/{id:[0-9]+}/receipts', function (RouteCollectorProxy $group): void {
    /**
     * @OA\Post(path="/expenses/{id}/receipts", operationId="addExpenseReceipts", summary="Add receipts to an expense", tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, description="Expense ID", @OA\Schema(type="integer")),
     *     @OA\RequestBody(required=true, @OA\MediaType(mediaType="multipart/form-data", @OA\Schema(type="object", required={"receipts[]"},
     *         @OA\Property(property="receipts[]", type="array", description="JPEG, PNG, WebP or PDF; 5 per expense, 5 MB each or the server limit", @OA\Items(type="string", format="binary"))
     *     ))),
     *     @OA\Response(response=201, description="Receipts added", @OA\JsonContent(type="object",
     *         @OA\Property(property="receipts", type="array", @OA\Items(ref="#/components/schemas/ExpenseReceipt")))),
     *     @OA\Response(response=400, description="No file, too many, too large or the wrong type"),
     *     @OA\Response(response=401, description="Sign-in required"),
     *     @OA\Response(response=403, description="Finance permission required"),
     *     @OA\Response(response=404, description="Expense not found"),
     *     @OA\Response(response=409, description="The status does not allow the change; a request's receipts change only while it is returned"),
     *     @OA\Response(response=413, description="The request is larger than the server accepts")
     * )
     */
    $group->post('', function (Request $request, Response $response, array $args): Response {
        return financeReceiptResult($response, static function () use ($request, $response, $args): Response {
            $added = (new ExpenseReceiptService())->add((int) $args['id'], $request->getUploadedFiles()['receipts'] ?? [], FinanceAuditService::currentActorId());

            return SlimUtils::renderJSON($response, ['receipts' => array_map(financeReceiptPayload(...), $added)], 201);
        });
    });

    /**
     * @OA\Get(path="/expenses/{id}/receipts/{receiptId}", operationId="getExpenseReceipt", summary="Open a receipt", tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, description="Expense ID", @OA\Schema(type="integer")),
     *     @OA\Parameter(name="receiptId", in="path", required=true, description="Receipt ID", @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="The stored bytes, never cached"),
     *     @OA\Response(response=401, description="Sign-in required"),
     *     @OA\Response(response=403, description="Finance permission required"),
     *     @OA\Response(response=404, description="Receipt not found on this expense")
     * )
     */
    $group->get('/{receiptId:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        return financeReceiptResult($response, static function () use ($response, $args): Response {
            $service = new ExpenseReceiptService();
            $receipt = $service->find((int) $args['id'], (int) $args['receiptId']);
            $response->getBody()->write($service->content($receipt));
            // Browsers will not run their PDF viewer in a sandboxed response, so a PDF is downloaded.
            $disposition = $receipt->getType() === 'application/pdf' ? 'attachment' : 'inline';
            $filename = 'receipt-' . $receipt->getId() . '.' . ExpenseReceiptService::EXTENSIONS[$receipt->getType()];

            return $response->withHeader('Content-Type', $receipt->getType())
                ->withHeader('Content-Disposition', $disposition . '; filename="' . $filename . '"; filename*=UTF-8\'\'' . rawurlencode($receipt->getName()))
                ->withHeader('X-Content-Type-Options', 'nosniff')
                ->withHeader('Content-Security-Policy', 'sandbox');
        });
    });

    /**
     * @OA\Delete(path="/expenses/{id}/receipts/{receiptId}", operationId="removeExpenseReceipt", summary="Remove a receipt", tags={"Finance"},
     *     security={{"ApiKeyAuth":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, description="Expense ID", @OA\Schema(type="integer")),
     *     @OA\Parameter(name="receiptId", in="path", required=true, description="Receipt ID", @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="Receipt removed; the history keeps its name"),
     *     @OA\Response(response=401, description="Sign-in required"),
     *     @OA\Response(response=403, description="Finance permission required"),
     *     @OA\Response(response=404, description="Receipt not found on this expense"),
     *     @OA\Response(response=409, description="The status does not allow the change; a request's receipts change only while it is returned")
     * )
     */
    $group->delete('/{receiptId:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        return financeReceiptResult($response, static function () use ($response, $args): Response {
            (new ExpenseReceiptService())->remove((int) $args['id'], (int) $args['receiptId'], FinanceAuditService::currentActorId());

            return SlimUtils::renderSuccessJSON($response);
        });
    });
})->add(new CSRFMiddleware())
    ->add(FinanceRoleAuthMiddleware::class)
    ->add(function (Request $request, RequestHandlerInterface $handler): Response {
        // PHP drops an oversized body, CSRF token included, so say why before CSRF refuses it.
        if ($request->getMethod() === 'POST' && SlimUtils::isBodyDiscardedForSize($request)) {
            return SlimUtils::renderErrorJSON(
                new \Slim\Psr7\Response(),
                sprintf(gettext('File size exceeds the server limit of %s'), ExpenseReceiptService::maxSizeLabel()),
                [],
                413
            );
        }

        // Receipts and refusals alike must not be stored by a browser or proxy.
        return $handler->handle($request)->withHeader('Cache-Control', 'private, no-store');
    });

function writeFinanceExpense(Request $request, Response $response, ?int $id, ?string $action = null): Response
{
    $data = (array) $request->getParsedBody();
    $service = new ExpenseService();
    $actorId = FinanceAuditService::currentActorId();
    try {
        $expense = $action === null ? $service->save($id, $data, $actorId) : $service->act($id, $action, $data, $actorId);
    } catch (ExpenseValidationException $e) {
        return SlimUtils::renderErrorJSON($response, $e->getMessage(), ['errors' => $e->errors], 400);
    } catch (OutOfBoundsException $e) {
        return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 404);
    } catch (DomainException $e) {
        return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 409);
    }
    return SlimUtils::renderJSON($response, financeExpensePayload($expense), $id === null ? 201 : 200);
}
