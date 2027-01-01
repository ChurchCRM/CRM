<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\ExpenseCategory;
use ChurchCRM\Portal\Auth\LoginAsPerson;
use ChurchCRM\Portal\Permissions\CorePortalCapabilities;
use ChurchCRM\Portal\Permissions\RequirePortalCapability;
use ChurchCRM\Portal\Auth\PortalContext;
use ChurchCRM\Portal\Auth\PortalPrincipal;
use ChurchCRM\Portal\Permissions\PortalAuthorizationService;
use ChurchCRM\Portal\PortalExpenseApprovalService;
use ChurchCRM\Portal\PortalExpenseService;
use ChurchCRM\Portal\PortalNav;
use ChurchCRM\Portal\PortalSelfService;
use ChurchCRM\Portal\PortalTwig;
use ChurchCRM\Service\ExpenseCategoryService;
use ChurchCRM\Service\ExpenseReceiptService;
use ChurchCRM\Service\ExpenseService;
use ChurchCRM\Service\GivingStatementService;
use ChurchCRM\Utils\DateTimeUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;
use Slim\Routing\RouteCollectorProxy;

// My Expenses (docs/design/expense-management.md §7): the member's own requests to be paid
// back. Every change goes through /api/portal/expenses, which Login as Person may not use,
// so its buttons and forms are left out then.
$portalExpenseText = static fn (array $expense): array => $expense + [
    'dateText' => DateTimeUtils::formatDate($expense['date']),
    'paidDateText' => $expense['paidDate'] === null ? null : DateTimeUtils::formatDate($expense['paidDate']),
];

$canApprove = static function (): bool {
    $principal = PortalContext::principal();

    return $principal instanceof PortalPrincipal && (new PortalAuthorizationService())->scopesFor($principal, CorePortalCapabilities::EXPENSES_APPROVE) !== [];
};

$portalExpense = static function (Request $request, int $id): array {
    try {
        return (new PortalExpenseService($request->getAttribute(PortalSelfService::ACTOR_ATTRIBUTE)))->detail($id);
    } catch (OutOfBoundsException $e) {
        throw new HttpNotFoundException($request, $e->getMessage(), $e);
    }
};

$portalExpenseForm = static function (Response $response, array $expense, string $title): Response {
    $postLimit = ini_parse_quantity((string) ini_get('post_max_size'));

    return PortalTwig::render($response, 'expenses/form.html.twig', [
        'pageTitle' => $title,
        'expense' => $expense,
        'categories' => array_map(
            static fn (ExpenseCategory $category): array => ['id' => $category->getId(), 'name' => $category->getName()],
            array_values(array_filter((new ExpenseCategoryService())->all(), static fn (ExpenseCategory $category): bool => (bool) $category->getActive()))
        ),
        'usTerms' => GivingStatementService::statementTermsSet() === GivingStatementService::TERMS_US,
        'maxFiles' => ExpenseReceiptService::MAX_FILES,
        'maxBytes' => ExpenseReceiptService::maxBytes(),
        'maxTotalBytes' => $postLimit > 0 ? (int) ($postLimit * 0.9) : 0,
        'maxSize' => ExpenseReceiptService::maxSizeLabel(),
    ], PortalNav::EXPENSES);
};

$group->group('/expenses', function (RouteCollectorProxy $group) use ($portalExpense, $portalExpenseForm, $portalExpenseText, $canApprove): void {
    $group->get('', static fn (Request $request, Response $response): Response => PortalTwig::render($response, 'expenses/index.html.twig', [
        'pageTitle' => gettext('My Expenses'),
        'expenses' => array_map($portalExpenseText, (new PortalExpenseService($request->getAttribute(PortalSelfService::ACTOR_ATTRIBUTE)))->cards()),
        'readOnly' => LoginAsPerson::isActive(),
        'canApprove' => $canApprove(),
        'activeTab' => 'mine',
    ], PortalNav::EXPENSES));

    $group->get('/new', static function (Request $request, Response $response) use ($portalExpenseForm): Response {
        if (LoginAsPerson::isActive()) {
            return $response->withStatus(303)->withHeader('Location', SystemURLs::getRootPath() . '/portal/expenses');
        }

        return $portalExpenseForm($response, [
            'payTo' => (new ExpenseService())->lastPayTo((int) $request->getAttribute(PortalSelfService::ACTOR_ATTRIBUTE)->getId()),
        ], gettext('New Request'));
    });

    $group->get('/{id:[0-9]+}', static function (Request $request, Response $response, array $args) use ($portalExpense, $portalExpenseText): Response {
        $expense = $portalExpenseText($portalExpense($request, (int) $args['id']));
        $expense['history'] = array_map(
            static fn (array $step): array => ['dateText' => DateTimeUtils::formatDate($step['date'], true)] + $step,
            $expense['history']
        );

        return PortalTwig::render($response, 'expenses/show.html.twig', [
            'pageTitle' => sprintf(gettext('Request #%s'), $expense['id']),
            'expense' => $expense,
            'readOnly' => LoginAsPerson::isActive(),
        ], PortalNav::EXPENSES);
    });

    $group->get('/{id:[0-9]+}/edit', static function (Request $request, Response $response, array $args) use ($portalExpense, $portalExpenseForm): Response {
        $expense = $portalExpense($request, (int) $args['id']);
        if (!$expense['canChange'] || LoginAsPerson::isActive()) {
            return $response->withStatus(303)->withHeader('Location', SystemURLs::getRootPath() . '/portal/expenses/' . $expense['id']);
        }

        return $portalExpenseForm($response, $expense, gettext('Change Request'));
    });
})->add(RequirePortalCapability::any(CorePortalCapabilities::EXPENSES_SUBMIT));

// To approve: the requests waiting for the person responsible for their area. The decision goes
// through /api/portal/expenses/{id}/decision.
$group->group('/expenses/approvals', function (RouteCollectorProxy $group): void {
    $group->get('', static fn (Request $request, Response $response): Response => PortalTwig::render($response, 'expenses/approvals.html.twig', [
        'pageTitle' => gettext('To Approve'),
        'requests' => array_map(
            static fn (array $expense): array => $expense + ['dateText' => DateTimeUtils::formatDate($expense['date'])],
            (new PortalExpenseApprovalService($request->getAttribute(PortalSelfService::ACTOR_ATTRIBUTE)))->cards()
        ),
        'readOnly' => LoginAsPerson::isActive(),
        'canApprove' => true,
        'activeTab' => 'approve',
    ], PortalNav::EXPENSES));
})->add(RequirePortalCapability::any(CorePortalCapabilities::EXPENSES_APPROVE));
