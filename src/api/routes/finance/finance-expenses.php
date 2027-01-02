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
     *     @OA\Response(response=409, description="The expense was canceled"),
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
     *     @OA\Response(response=409, description="The expense was canceled")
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
