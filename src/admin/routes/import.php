<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\EventQuery;
use ChurchCRM\Exceptions\PersonDeletionBlockedException;
use ChurchCRM\model\ChurchCRM\ImportBatchQuery;
use ChurchCRM\Service\FlashService;
use ChurchCRM\Service\ImportBatchService;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Utils\LoggerUtils;
use ChurchCRM\Slim\Middleware\Request\Auth\AdminRoleAuthMiddleware;
use ChurchCRM\view\PageHeader;
use Propel\Runtime\ActiveQuery\Criteria;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;
use Slim\Routing\RouteCollectorProxy;
use Slim\Views\PhpRenderer;

$app->group('/import', function (RouteCollectorProxy $group): void {
    $group->get('', function (Request $request, Response $response): Response {
        $renderer = new PhpRenderer(__DIR__ . '/../views/');

        return $renderer->render($response, 'import.php', [
            'sRootPath'     => SystemURLs::getRootPath(),
            'sPageTitle'    => gettext('Import Data'),
            'sPageSubtitle' => gettext('Import data from external sources'),
            'sPageHeaderButtons' => PageHeader::buttons([
                ['label' => gettext('Import Batches'), 'url' => '/admin/import/batches', 'icon' => 'fa-clock-rotate-left'],
            ]),
            'aBreadcrumbs'  => PageHeader::breadcrumbs([
                [gettext('Admin'), '/admin/'],
                [gettext('Set Up Your Data'), '/admin/setup'],
                [gettext('Import Data')],
            ]),
        ]);
    });

    $group->get('/batches', function (Request $request, Response $response): Response {
        return renderImportBatches($response);
    });

    $group->get('/batches/{id:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        $verification = (new ImportBatchService())->verification((int) $args['id']);
        if ($verification === null) {
            throw new HttpNotFoundException($request);
        }

        return renderImportBatches($response, $verification);
    });

    $group->get('/batches/{id:[0-9]+}/skipped.csv', function (Request $request, Response $response, array $args): Response {
        $download = (new ImportBatchService())->skippedDownload((int) $args['id']);
        if ($download === null) {
            throw new HttpNotFoundException($request);
        }
        $response->getBody()->write($download['csv']);

        return $response
            ->withHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $download['filename'] . '"')
            ->withHeader('Cache-Control', 'no-store');
    });

    $group->post('/batches/{id:[0-9]+}', function (Request $request, Response $response, array $args): Response {
        $id = (int) $args['id'];
        $confirmation = ((array) $request->getParsedBody())['confirmation'] ?? '';
        $location = SystemURLs::getRootPath() . '/admin/import/batches';
        try {
            $kept = (new ImportBatchService())->remove($id, is_string($confirmation) ? $confirmation : '');
            if ($kept === []) {
                FlashService::set(gettext('Import batch removed.'));
            } else {
                FlashService::set(sprintf(
                    ngettext(
                        'Import batch removed. %1$d imported value stayed on an existing person: %2$s',
                        'Import batch removed. %1$d imported values stayed on existing people: %2$s',
                        count($kept)
                    ),
                    count($kept),
                    implode(' ', array_slice($kept, 0, 10))
                ), 'warning');
            }
        } catch (DomainException | PersonDeletionBlockedException | UnexpectedValueException $error) {
            FlashService::set($error->getMessage(), 'danger');
            $location .= '/' . $id;
        } catch (Throwable $error) {
            LoggerUtils::getAppLogger()->error('Import batch removal failed', ['batchId' => $id, 'exception' => $error::class]);
            FlashService::set(gettext('The import batch could not be removed. Try again.'), 'danger');
            $location .= '/' . $id;
        }

        return $response->withStatus(303)->withHeader('Location', $location);
    })->add(new CSRFMiddleware());

    $group->get('/people', function (Request $request, Response $response, array $_args): Response {
        $renderer = new PhpRenderer(__DIR__ . '/../views/');

        $pageArgs = [
            'sRootPath'     => SystemURLs::getRootPath(),
            'sPageTitle'    => gettext('Import People'),
            'sPageSubtitle' => gettext('Upload a CSV to create families and people in bulk.'),
            'aBreadcrumbs'  => importFlowBreadcrumbs(gettext('Import People')),
            'sPageHeaderButtons' => PageHeader::buttons([
                ['label' => gettext('Import Attendance CSV'), 'url' => '/admin/import/attendance', 'icon' => 'fa-user-check'],
                ['label' => gettext('Download CSV Template'), 'url' => '/admin/api/import/csv/families', 'icon' => 'fa-download'],
                ['label' => gettext('Import Group Rosters'), 'url' => '/admin/import/rosters', 'icon' => 'fa-people-group'],
            ]),
        ];

        return $renderer->render($response, 'csv-import.php', $pageArgs);
    });

    $group->get('/attendance', function (Request $request, Response $response, array $_args): Response {
        $renderer = new PhpRenderer(__DIR__ . '/../views/');

        return $renderer->render($response, 'attendance-import.php', [
            'sRootPath'     => SystemURLs::getRootPath(),
            'sPageTitle'    => gettext('Import Attendance CSV'),
            'sPageSubtitle' => gettext('Check people in to an event from a scanner or kiosk export.'),
            'aBreadcrumbs'  => PageHeader::breadcrumbs([
                [gettext('Admin'), '/admin/'],
                [gettext('Import Attendance CSV')],
            ]),
            'events'        => EventQuery::create()
                ->filterByInActive(1, Criteria::NOT_EQUAL)
                ->orderByStart(Criteria::DESC)
                ->find(),
        ]);
    });

    $group->get('/rosters', function (Request $request, Response $response): Response {
        $renderer = new PhpRenderer(__DIR__ . '/../views/');
        return $renderer->render($response, 'csv-import.php', [
            'sRootPath' => SystemURLs::getRootPath(),
            'sPageTitle' => gettext('Import Group Rosters'),
            'sPageSubtitle' => gettext('Add people to groups from a CSV with one membership per row.'),
            'aBreadcrumbs' => importFlowBreadcrumbs(gettext('Import Group Rosters')),
            'rosterImport' => true,
        ]);
    });
})->add(AdminRoleAuthMiddleware::class);

function importFlowBreadcrumbs(string $page): array
{
    if (!AuthenticationManager::getCurrentUser()->isAdmin()) {
        return PageHeader::breadcrumbs([[gettext('Finance Settings'), '/admin/finance'], [$page]]);
    }

    return PageHeader::breadcrumbs([
        [gettext('Admin'), '/admin/'],
        [gettext('Set Up Your Data'), '/admin/setup'],
        [gettext('Import Data'), '/admin/import'],
        [$page],
    ]);
}

function renderImportBatches(Response $response, ?array $verification = null): Response
{
    $renderer = new PhpRenderer(__DIR__ . '/../views/');
    $breadcrumbs = [
        [gettext('Admin'), '/admin/'],
        [gettext('Import Data'), '/admin/import'],
        [gettext('Import Batches'), '/admin/import/batches'],
    ];
    $title = $verification === null ? gettext('Import Batches') : gettext('Check Import');
    if ($verification !== null) {
        $breadcrumbs[] = [$title];
    }

    return $renderer->render($response->withHeader('Cache-Control', 'no-store'), 'import-batches.php', [
        'sPageTitle' => $title,
        'aBreadcrumbs' => PageHeader::breadcrumbs($breadcrumbs),
        'verification' => $verification,
        'labels' => ImportBatchService::labels(),
        'batches' => $verification === null ? ImportBatchQuery::create()->orderById('desc')->find() : [],
        'flash' => FlashService::take(),
    ]);
}
