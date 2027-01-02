<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Exceptions\ExpenseValidationException;
use ChurchCRM\model\ChurchCRM\Expense;
use ChurchCRM\Service\DonationFundService;
use ChurchCRM\Service\ExpenseCategoryService;
use ChurchCRM\Service\ExpenseReceiptService;
use ChurchCRM\Service\ExpenseService;
use ChurchCRM\Service\ExpenseStatus;
use ChurchCRM\Service\FinanceAuditService;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\CsvExporter;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpNotFoundException;
use Slim\Routing\RouteCollectorProxy;
use Slim\Views\PhpRenderer;

$app->group('/expenses', function (RouteCollectorProxy $group): void {
    $group->get('', function (Request $request, Response $response): Response {
        $filters = array_filter(
            array_intersect_key($request->getQueryParams(), array_flip(['from', 'to', 'categoryId', 'fundId', 'status', 'q', 'noReceipt'])),
            is_string(...)
        );
        $list = (new ExpenseService())->listing($filters);
        return renderExpensePage($response, 'list', gettext('Expenses'), $list + [
            'filters' => $filters,
            'categories' => (new ExpenseCategoryService())->all(),
            'funds' => (new DonationFundService())->getAllFunds(),
        ], [
            ['label' => gettext('Record Expense'), 'adminOnly' => false, 'url' => '/finance/expenses/new', 'icon' => 'fa-plus', 'class' => 'btn-primary'],
            ['label' => gettext('Expense Categories'), 'adminOnly' => false, 'url' => '/finance/expenses/categories', 'icon' => 'fa-tags'],
        ]);
    });

    $group->get('/export', function (Request $request, Response $response): Response {
        $export = new CsvExporter();
        $export->insertHeaders([
            gettext('ID'), gettext('Date'), gettext('Payee'), gettext('Category'), gettext('Fund'),
            gettext('Amount'), gettext('Status'), gettext('Description'), gettext('Method'), gettext('Reference'),
        ]);
        $methods = ExpenseService::methods();
        foreach ((new ExpenseService())->matching($request->getQueryParams()) as $expense) {
            $export->insertRow([
                $expense->getId(),
                $expense->getDate('Y-m-d'),
                $expense->getPayee(),
                $expense->getExpenseCategory()->getName(),
                $expense->getDonationFund()?->getName(),
                $expense->getAmount(),
                ExpenseStatus::from($expense->getStatus())->label(),
                $expense->getDescription(),
                $methods[$expense->getMethod()] ?? '',
                $expense->getReference(),
            ]);
        }
        $response->getBody()->write($export->getContent());

        return $response->withHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->withHeader('Content-Disposition', 'attachment; filename="expenses.csv"')
            ->withHeader('Cache-Control', 'private, no-store');
    });

    $group->map(['GET', 'POST'], '/new', function (Request $request, Response $response): Response {
        return expenseEditor($request, $response);
    });

    $group->map(['GET', 'POST'], '/{id:[0-9]+}/edit', function (Request $request, Response $response, array $args): Response {
        return expenseEditor($request, $response, (int) $args['id']);
    });

    $group->map(['GET', 'POST'], '/categories', function (Request $request, Response $response): Response {
        return expenseCategories($request, $response);
    });

    $group->post('/categories/{id:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        return expenseCategories($request, $response, (int) $args['id']);
    });

    $group->map(['GET', 'POST'], '/{id:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        $id = (int) $args['id'];
        $service = new ExpenseService();
        $expense = findExpenseForPage($request, $service, $id);
        $data = (array) $request->getParsedBody();
        $errors = [];
        $conflict = '';
        if ($request->getMethod() === 'POST') {
            $actorId = FinanceAuditService::currentActorId();
            try {
                match ($data['action'] ?? '') {
                    'addReceipts' => (new ExpenseReceiptService())->add($id, $request->getUploadedFiles()['receipts'] ?? [], $actorId),
                    'removeReceipt' => (new ExpenseReceiptService())->remove($id, InputUtils::filterInt($data['receiptId'] ?? 0), $actorId),
                    default => $service->cancel($id, $data, $actorId),
                };
                return SlimUtils::renderRedirect($response, SystemURLs::getRootPath() . '/finance/expenses/' . $id);
            } catch (ExpenseValidationException $e) {
                $errors = $e->errors;
                $response = $response->withStatus(400);
            } catch (DomainException $e) {
                $conflict = $e->getMessage();
                $response = $response->withStatus(409);
            } catch (OutOfBoundsException $e) {
                throw new HttpNotFoundException($request, $e->getMessage(), $e);
            }
        }

        return renderExpensePage($response, 'detail', sprintf(gettext('Expense #%s'), $id), [
            'expense' => $expense,
            'receipts' => (new ExpenseReceiptService())->all($id),
            'uploadTooLarge' => ($request->getQueryParams()['upload'] ?? '') === 'too-large',
            'history' => $service->history($id),
            'categories' => (new ExpenseCategoryService())->all(),
            'funds' => (new DonationFundService())->getAllFunds(),
            'data' => $data,
            'errors' => $errors,
            'conflict' => $conflict,
        ], ExpenseStatus::from($expense->getStatus())->canCancel() ? [[
            'label' => gettext('Edit'), 'adminOnly' => false, 'url' => '/finance/expenses/' . $id . '/edit', 'icon' => 'fa-pencil',
        ]] : []);
    });
})->add(new CSRFMiddleware())->add(function (Request $request, RequestHandlerInterface $handler): Response {
    // PHP drops an oversized body, CSRF token included, so go back to the form and say why.
    if ($request->getMethod() === 'POST' && SlimUtils::isBodyDiscardedForSize($request)) {
        return SlimUtils::renderRedirect(new \Slim\Psr7\Response(), $request->getUri()->getPath() . '?upload=too-large');
    }

    return $handler->handle($request);
});

function expenseEditor(Request $request, Response $response, ?int $id = null): Response
{
    $service = new ExpenseService();
    $expense = $id === null ? null : findExpenseForPage($request, $service, $id);
    if ($request->getMethod() === 'GET' && $expense !== null && !ExpenseStatus::from($expense->getStatus())->canCancel()) {
        return SlimUtils::renderRedirect($response, SystemURLs::getRootPath() . '/finance/expenses/' . $id);
    }
    $data = $expense === null ? ['date' => DateTimeUtils::getTodayDate()]
        : ExpenseService::snapshot($expense) + ['version' => $expense->getVersion()];
    $errors = [];
    $conflict = '';
    if ($request->getMethod() === 'POST') {
        $data = (array) $request->getParsedBody();
        try {
            $saved = $service->save($id, $data, FinanceAuditService::currentActorId(), $request->getUploadedFiles()['receipts'] ?? null);
            return SlimUtils::renderRedirect($response, SystemURLs::getRootPath() . '/finance/expenses/' . $saved->getId());
        } catch (ExpenseValidationException $e) {
            $errors = $e->errors;
            $response = $response->withStatus(400);
        } catch (DomainException $e) {
            $conflict = $e->getMessage();
            $response = $response->withStatus(409);
        }
    }

    return renderExpensePage($response, 'editor', $expense === null ? gettext('Record Expense') : gettext('Edit Expense'), [
        'data' => $data,
        'errors' => $errors,
        'conflict' => $conflict,
        'isNew' => $id === null,
        'uploadTooLarge' => ($request->getQueryParams()['upload'] ?? '') === 'too-large',
        'backUrl' => '/finance/expenses' . ($id === null ? '' : '/' . $id),
        'categories' => (new ExpenseCategoryService())->all(),
        'funds' => (new DonationFundService())->getAllFunds(),
    ]);
}

function expenseCategories(Request $request, Response $response, ?int $id = null): Response
{
    $service = new ExpenseCategoryService();
    $data = [];
    $errors = [];
    $problem = '';
    if ($request->getMethod() === 'POST') {
        $data = (array) $request->getParsedBody();
        try {
            if ($id !== null && ($data['action'] ?? '') === 'delete') {
                $service->delete($id);
            } else {
                $service->save($id, $data);
            }
            return SlimUtils::renderRedirect($response, SystemURLs::getRootPath() . '/finance/expenses/categories');
        } catch (ExpenseValidationException $e) {
            $errors = $e->errors;
            $response = $response->withStatus(400);
        } catch (DomainException $e) {
            $problem = $e->getMessage();
            $response = $response->withStatus(409);
        } catch (OutOfBoundsException $e) {
            throw new HttpNotFoundException($request, $e->getMessage(), $e);
        }
    }

    return renderExpensePage($response, 'categories', gettext('Expense Categories'), [
        'categories' => $service->all(),
        'funds' => (new DonationFundService())->getAllFunds(),
        'data' => $data,
        'errors' => $errors,
        'problem' => $problem,
        'errorId' => $id,
    ]);
}

function findExpenseForPage(Request $request, ExpenseService $service, int $id): Expense
{
    try {
        return $service->find($id);
    } catch (OutOfBoundsException $e) {
        throw new HttpNotFoundException($request, $e->getMessage(), $e);
    }
}

function renderExpensePage(Response $response, string $template, string $title, array $data, array $buttons = []): Response
{
    return (new PhpRenderer(__DIR__ . '/../views/expenses/'))->render($response, $template . '.php', $data + [
        'sPageTitle' => $title,
        'aBreadcrumbs' => PageHeader::breadcrumbs([
            [gettext('Finance'), '/finance/'],
            [gettext('Expenses'), '/finance/expenses'],
            ...($template === 'list' ? [] : [[$title]]),
        ]),
        'sPageHeaderButtons' => PageHeader::buttons($buttons),
        'expenseUrl' => SystemURLs::getRootPath() . '/finance/expenses',
    ]);
}
