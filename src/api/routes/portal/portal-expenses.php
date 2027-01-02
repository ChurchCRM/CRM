<?php

use ChurchCRM\Exceptions\ExpenseValidationException;
use ChurchCRM\Portal\Auth\LoginAsPerson;
use ChurchCRM\Portal\Auth\PortalSessionMiddleware;
use ChurchCRM\Portal\Permissions\CorePortalCapabilities;
use ChurchCRM\Portal\Permissions\RequirePortalCapability;
use ChurchCRM\Portal\PortalApiMiddleware;
use ChurchCRM\Portal\PortalExpenseApprovalService;
use ChurchCRM\Portal\PortalExpenseService;
use ChurchCRM\Portal\PortalSelfService;
use ChurchCRM\Service\ExpenseReceiptService;
use ChurchCRM\Service\ExpenseService;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\ReceiptResponse;
use Laminas\Diactoros\Response as Psr7Response;
use OpenApi\Annotations as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Routing\RouteCollectorProxy;

/*
 * `/api/portal/expenses` — a member's own requests to be paid back, with the rules
 * of portal-giving.php: the actor is the session's person, no person id is accepted,
 * an API key is refused, and every write carries the CSRF token. Anyone else's
 * request or receipt, a spouse's included, answers 404.
 */

$portalExpenseGuard = static function (Request $request, RequestHandlerInterface $handler): Response {
    if (LoginAsPerson::isActive() && LoginAsPerson::isWriteMethod($request->getMethod())) {
        return SlimUtils::renderErrorJSON(new Psr7Response(), gettext('Expenses cannot be changed while you are signed in as another person.'), ['reason' => 'login_as_person'], 409);
    }
    // PHP drops an oversized body, so say why before its fields are reported missing.
    if ($request->getMethod() === 'POST' && SlimUtils::isBodyDiscardedForSize($request)) {
        return SlimUtils::renderErrorJSON(new Psr7Response(), gettext('The files are too large to send together. Leave one out, or choose smaller files.'), [], 413);
    }

    return $handler->handle($request)->withHeader('Cache-Control', 'private, no-store');
};

$actorOf = static fn (Request $request) => $request->getAttribute(PortalSelfService::ACTOR_ATTRIBUTE);

$expenseResult = static function (Response $response, callable $action): Response {
    try {
        return $action();
    } catch (ExpenseValidationException $e) {
        return SlimUtils::renderErrorJSON($response, $e->errors['receipts'] ?? $e->errors['reason'] ?? $e->getMessage(), ['errors' => $e->errors], 400);
    } catch (OutOfBoundsException $e) {
        return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 404);
    } catch (DomainException $e) {
        return SlimUtils::renderErrorJSON($response, $e->getMessage(), [], 409);
    }
};

$submitExpense = static fn (Request $request, Response $response, ?int $id): Response => $expenseResult($response, static function () use ($request, $response, $id, $actorOf): Response {
    $actor = $actorOf($request);
    $data = (array) $request->getParsedBody();
    $remove = $id === null ? [] : array_unique(array_map(InputUtils::filterInt(...), array_filter((array) ($data['removeReceipts'] ?? []), is_scalar(...))));
    $expense = (new ExpenseService())->submitOwn($id, $data, (int) $actor->getId(), $request->getUploadedFiles()['receipts'] ?? null, $remove);

    return SlimUtils::renderJSON($response, (new PortalExpenseService($actor))->detail($expense->getId()), $id === null ? 201 : 200);
});

/**
 * @OA\Schema(
 *     schema="PortalExpense", type="object",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="version", type="integer"),
 *     @OA\Property(property="status", type="string", enum={"area_review","finance_review","returned","approved","paid","donated","declined","cancelled"}),
 *     @OA\Property(property="statusLabel", type="string", example="Waiting for Finance"),
 *     @OA\Property(property="reason", type="string", nullable=true, description="Why it was sent back, declined or canceled, or its payment undone"),
 *     @OA\Property(property="date", type="string", format="date"),
 *     @OA\Property(property="amount", type="string", example="42.50"),
 *     @OA\Property(property="amount_formatted", type="string"),
 *     @OA\Property(property="categoryId", type="integer"),
 *     @OA\Property(property="category", type="string"),
 *     @OA\Property(property="description", type="string"),
 *     @OA\Property(property="payTo", type="string", nullable=true, description="How the member asked to be paid; only they and Finance see it"),
 *     @OA\Property(property="donate", type="boolean", description="The member keeps it as their donation and is not paid back"),
 *     @OA\Property(property="paidDate", type="string", format="date", nullable=true),
 *     @OA\Property(property="method", type="string", nullable=true, description="How it was paid, as a label"),
 *     @OA\Property(property="canChange", type="boolean"),
 *     @OA\Property(property="canCancel", type="boolean")
 * )
 * @OA\Schema(
 *     schema="PortalExpenseForm", type="object", required={"date","amount","categoryId","description"},
 *     @OA\Property(property="date", type="string", format="date", description="The date on the receipt"),
 *     @OA\Property(property="amount", type="string", example="42.50"),
 *     @OA\Property(property="categoryId", type="integer", description="An active expense category"),
 *     @OA\Property(property="description", type="string", maxLength=255),
 *     @OA\Property(property="payTo", type="string", maxLength=255, description="Optional"),
 *     @OA\Property(property="donate", type="string", enum={"0","1"}, description="1 keeps the expense as a donation, so payTo is ignored"),
 *     @OA\Property(property="receipts[]", type="array", description="JPEG, PNG, WebP or PDF; 5 per request, 5 MB each or the server limit", @OA\Items(type="string", format="binary"))
 * )
 */
$app->group('/portal/expenses', function (RouteCollectorProxy $group) use ($actorOf, $expenseResult, $submitExpense): void {
    /**
     * @OA\Get(path="/portal/expenses", operationId="portalExpenses", summary="The signed-in member's own expense requests, newest first", tags={"Member Portal"},
     *     @OA\Response(response=200, description="The member's requests", @OA\JsonContent(type="object",
     *         @OA\Property(property="expenses", type="array", @OA\Items(ref="#/components/schemas/PortalExpense")))),
     *     @OA\Response(response=403, description="Not signed in as a person, or an API key was sent"),
     *     @OA\Response(response=404, description="My Expenses or Finance is off")
     * )
     */
    $group->get('', static fn (Request $request, Response $response): Response => SlimUtils::renderJSON($response, [
        'expenses' => (new PortalExpenseService($actorOf($request)))->cards(),
    ]));

    /**
     * @OA\Post(path="/portal/expenses", operationId="portalAddExpense", summary="Ask to be paid back, with the receipt", tags={"Member Portal"},
     *     @OA\RequestBody(required=true, @OA\MediaType(mediaType="multipart/form-data", @OA\Schema(ref="#/components/schemas/PortalExpenseForm"))),
     *     @OA\Response(response=201, description="The request, waiting for Finance", @OA\JsonContent(ref="#/components/schemas/PortalExpense")),
     *     @OA\Response(response=400, description="A field is missing or wrong, or there is no usable receipt; errors are keyed by field"),
     *     @OA\Response(response=403, description="Not signed in as a person, an API key was sent, or the CSRF token is missing"),
     *     @OA\Response(response=404, description="My Expenses or Finance is off"),
     *     @OA\Response(response=409, description="Refused during Login as Person"),
     *     @OA\Response(response=413, description="The files together are larger than the server accepts")
     * )
     */
    $group->post('', static fn (Request $request, Response $response): Response => $submitExpense($request, $response, null));

    /**
     * @OA\Get(path="/portal/expenses/{id}", operationId="portalExpense", summary="One of the member's own requests, with its receipts and history", tags={"Member Portal"},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="The request", @OA\JsonContent(allOf={
     *         @OA\Schema(ref="#/components/schemas/PortalExpense"),
     *         @OA\Schema(type="object",
     *             @OA\Property(property="receipts", type="array", @OA\Items(ref="#/components/schemas/ExpenseReceipt")),
     *             @OA\Property(property="history", type="array", @OA\Items(type="object",
     *                 @OA\Property(property="date", type="string"),
     *                 @OA\Property(property="label", type="string"),
     *                 @OA\Property(property="reason", type="string", nullable=true)
     *             ))
     *         )
     *     })),
     *     @OA\Response(response=403, description="Not signed in as a person, or an API key was sent"),
     *     @OA\Response(response=404, description="Not one of the member's own requests, or My Expenses is off")
     * )
     */
    $group->get('/{id:[0-9]+}', static fn (Request $request, Response $response, array $args): Response => $expenseResult(
        $response,
        static fn (): Response => SlimUtils::renderJSON($response, (new PortalExpenseService($actorOf($request)))->detail((int) $args['id']))
    ));

    /**
     * @OA\Post(path="/portal/expenses/{id}/resubmit", operationId="portalResubmitExpense", summary="Change a request that was sent back, and send it again", tags={"Member Portal"},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\RequestBody(required=true, @OA\MediaType(mediaType="multipart/form-data", @OA\Schema(allOf={
     *         @OA\Schema(ref="#/components/schemas/PortalExpenseForm"),
     *         @OA\Schema(type="object", required={"version"},
     *             @OA\Property(property="version", type="integer"),
     *             @OA\Property(property="removeReceipts[]", type="array", description="Ids of receipts to remove; one receipt must remain", @OA\Items(type="integer"))
     *         )
     *     }))),
     *     @OA\Response(response=200, description="The request, waiting for Finance again", @OA\JsonContent(ref="#/components/schemas/PortalExpense")),
     *     @OA\Response(response=400, description="A field is missing or wrong, or no receipt would remain; errors are keyed by field"),
     *     @OA\Response(response=403, description="Not signed in as a person, an API key was sent, or the CSRF token is missing"),
     *     @OA\Response(response=404, description="Not one of the member's own requests, or a receipt that is not on it"),
     *     @OA\Response(response=409, description="It was not sent back, it changed meanwhile, or Login as Person is active"),
     *     @OA\Response(response=413, description="The files together are larger than the server accepts")
     * )
     */
    $group->post('/{id:[0-9]+}/resubmit', static fn (Request $request, Response $response, array $args): Response => $submitExpense($request, $response, (int) $args['id']));

    /**
     * @OA\Post(path="/portal/expenses/{id}/cancel", operationId="portalCancelExpense", summary="Cancel a request that is not paid yet", tags={"Member Portal"},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\RequestBody(required=true, @OA\JsonContent(type="object", required={"version"}, @OA\Property(property="version", type="integer"))),
     *     @OA\Response(response=200, description="The canceled request", @OA\JsonContent(ref="#/components/schemas/PortalExpense")),
     *     @OA\Response(response=403, description="Not signed in as a person, an API key was sent, or the CSRF token is missing"),
     *     @OA\Response(response=404, description="Not one of the member's own requests"),
     *     @OA\Response(response=409, description="Already paid, declined or canceled, it changed meanwhile, or Login as Person is active")
     * )
     */
    $group->post('/{id:[0-9]+}/cancel', static fn (Request $request, Response $response, array $args): Response => $expenseResult(
        $response,
        static function () use ($request, $response, $args, $actorOf): Response {
            $actor = $actorOf($request);
            (new ExpenseService())->withdraw((int) $args['id'], (array) $request->getParsedBody(), (int) $actor->getId());

            return SlimUtils::renderJSON($response, (new PortalExpenseService($actor))->detail((int) $args['id']));
        }
    ));

    /**
     * @OA\Get(path="/portal/expenses/{id}/receipts/{receiptId}", operationId="portalExpenseReceipt", summary="Open a receipt of one's own request, or of one waiting for the approver", tags={"Member Portal"},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="receiptId", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="The stored bytes, never cached"),
     *     @OA\Response(response=403, description="Not signed in as a person, or an API key was sent"),
     *     @OA\Response(response=404, description="Not a receipt of one of the member's own requests")
     * )
     */
    $group->get('/{id:[0-9]+}/receipts/{receiptId:[0-9]+}', static fn (Request $request, Response $response, array $args): Response => $expenseResult(
        $response,
        static function () use ($request, $response, $args, $actorOf): Response {
            $actorId = (int) $actorOf($request)->getId();
            $expenses = new ExpenseService();
            try {
                $expense = $expenses->findOwn((int) $args['id'], $actorId);
            } catch (OutOfBoundsException) {
                $expense = $expenses->findAwaiting((int) $args['id'], $actorId);
            }
            $service = new ExpenseReceiptService();
            $receipt = $service->find($expense->getId(), (int) $args['receiptId']);

            return ReceiptResponse::create($response, $receipt, $service->content($receipt));
        }
    ));
})->add(new CSRFMiddleware())->add($portalExpenseGuard)->add(RequirePortalCapability::any(CorePortalCapabilities::EXPENSES_SUBMIT))
    ->add(new PortalApiMiddleware())->add(new PortalSessionMiddleware());

/**
 * @OA\Schema(
 *     schema="PortalExpenseApproval", type="object",
 *     @OA\Property(property="id", type="integer"),
 *     @OA\Property(property="version", type="integer"),
 *     @OA\Property(property="requester", type="string"),
 *     @OA\Property(property="date", type="string", format="date", description="The date on the receipt"),
 *     @OA\Property(property="amount", type="string", example="42.50"),
 *     @OA\Property(property="amount_formatted", type="string"),
 *     @OA\Property(property="category", type="string"),
 *     @OA\Property(property="description", type="string"),
 *     @OA\Property(property="receipts", type="array", @OA\Items(ref="#/components/schemas/ExpenseReceipt"))
 * )
 */
$app->group('/portal/expenses', function (RouteCollectorProxy $group) use ($actorOf, $expenseResult): void {
    /**
     * @OA\Get(path="/portal/expenses/approvals", operationId="portalExpenseApprovals", summary="The requests waiting for the signed-in approver, oldest first", tags={"Member Portal"},
     *     @OA\Response(response=200, description="Requests in the categories the member approves. Payment details are never included", @OA\JsonContent(type="object",
     *         @OA\Property(property="expenses", type="array", @OA\Items(ref="#/components/schemas/PortalExpenseApproval")))),
     *     @OA\Response(response=403, description="Not signed in as a person, an API key was sent, or the member approves no category"),
     *     @OA\Response(response=404, description="My Expenses or Finance is off")
     * )
     */
    $group->get('/approvals', static fn (Request $request, Response $response): Response => SlimUtils::renderJSON($response, [
        'expenses' => (new PortalExpenseApprovalService($actorOf($request)))->cards(),
    ]));

    /**
     * @OA\Post(path="/portal/expenses/{id}/decision", operationId="portalExpenseDecision", summary="Approve, send back or decline a request waiting for the approver", tags={"Member Portal"},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer")),
     *     @OA\RequestBody(required=true, @OA\JsonContent(type="object", required={"decision","version"},
     *         @OA\Property(property="decision", type="string", enum={"approve","return","decline"}),
     *         @OA\Property(property="version", type="integer"),
     *         @OA\Property(property="reason", type="string", maxLength=255, description="Required to send back or decline; the requester reads it"))),
     *     @OA\Response(response=200, description="Approved requests go to Finance; the others leave the approver list", @OA\JsonContent(type="object", @OA\Property(property="id", type="integer"), @OA\Property(property="decision", type="string"))),
     *     @OA\Response(response=400, description="The decision is unknown or the reason is missing"),
     *     @OA\Response(response=403, description="Not signed in as a person, an API key was sent, the CSRF token is missing, or the member approves no category"),
     *     @OA\Response(response=404, description="Not waiting for this approver, including a request that moved on or whose category has another approver"),
     *     @OA\Response(response=409, description="It changed meanwhile, or Login as Person is active")
     * )
     */
    $group->post('/{id:[0-9]+}/decision', static fn (Request $request, Response $response, array $args): Response => $expenseResult(
        $response,
        static function () use ($request, $response, $args, $actorOf): Response {
            $data = (array) $request->getParsedBody();
            $id = (int) $args['id'];
            (new PortalExpenseApprovalService($actorOf($request)))->decide($id, is_string($data['decision'] ?? null) ? $data['decision'] : '', $data);

            return SlimUtils::renderJSON($response, ['id' => $id, 'decision' => $data['decision']]);
        }
    ));
})->add(new CSRFMiddleware())->add($portalExpenseGuard)->add(RequirePortalCapability::any(CorePortalCapabilities::EXPENSES_APPROVE))
    ->add(new PortalApiMiddleware())->add(new PortalSessionMiddleware());
