<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Bootstrapper;
use ChurchCRM\dto\Cart;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\Service\ClassificationService;
use ChurchCRM\Service\CustomFieldService;
use ChurchCRM\Service\DirectoryListingService;
use ChurchCRM\Service\DirectoryReportPreferences;
use ChurchCRM\Service\DirectoryReportService;
use ChurchCRM\Service\FamilyStatusReportService;
use ChurchCRM\Service\PeopleReportService;
use ChurchCRM\Slim\Middleware\Request\Auth\EditRecordsRoleAuthMiddleware;
use ChurchCRM\Slim\Middleware\Request\Auth\StaffRoleAuthMiddleware;
use ChurchCRM\Utils\CsvExporter;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\PdfResponse;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;
use Slim\Exception\HttpForbiddenException;
use Slim\Routing\RouteCollectorProxy;
use Slim\Views\PhpRenderer;

// Reports -> People Reports: the people queries of the frozen Query View
// (issue #9995) rebuilt as an MVC page on Propel. Staff can read reports. CSV downloads require canExportPeopleLists().
$app->group('/reports', function (RouteCollectorProxy $group): void {
    $group->get('', 'getPeopleReportsIndex');
    $group->get('/', 'getPeopleReportsIndex');
    $group->get('/letters-and-labels', 'getLettersAndLabels');
    $group->get('/directory', 'getPeopleDirectory');
    $group->get('/status-mismatches', 'getStatusMismatches')->add(EditRecordsRoleAuthMiddleware::class);
    $group->get('/{slug:[a-z-]+}', 'getPeopleReport');
    $group->get('/{slug:[a-z-]+}/csv', 'getPeopleReportCsv');
    $group->post('/directory', 'postPeopleDirectory');
})->add(StaffRoleAuthMiddleware::class);

function getPeopleReportsIndex(Request $request, Response $response, array $args): Response
{
    $renderer = new PhpRenderer(__DIR__ . '/../views/');
    $links = [
        [
            'href' => '/people/reports/directory',
            'title' => gettext('People Directory'),
            'description' => gettext('Printable directory of all people, grouped by family'),
        ],
        [
            'href' => '/people/reports/letters-and-labels',
            'title' => gettext('Letters & Mailing Labels'),
            'description' => gettext('Generate letters and mailing labels'),
        ],
    ];

    $user = AuthenticationManager::getCurrentUser();
    $cleanupLinks = [];
    if ($user->isEditRecordsEnabled()) {
        $cleanupLinks[] = [
            'href' => '/people/reports/status-mismatches',
            'title' => gettext('Status Mismatches'),
            'description' => gettext('Families and people whose active status disagrees'),
        ];
    }
    if ($user->isEmailEnabled()) {
        $cleanupLinks[] = [
            'href' => '/people/email/duplicate',
            'title' => gettext('Duplicate Emails'),
            'description' => gettext("A shared email address can't be used to sign in to the member portal"),
        ];
        $cleanupLinks[] = [
            'href' => '/people/email/missing',
            'title' => gettext('People Without Emails'),
            'description' => gettext('People with no personal or work email on record'),
        ];
    }

    foreach ((new PeopleReportService())->getReports() as $slug => $report) {
        $links[] = [
            'id' => 'report-' . $slug,
            'href' => '/people/reports/' . $slug,
            'title' => $report['name'],
            'description' => $report['description'],
        ];
    }
    $collator = new Collator((string) Bootstrapper::getCurrentLocale()->getLocale());
    usort($links, static fn (array $left, array $right): int => $collator->compare($left['title'], $right['title']));

    return $renderer->render($response, 'reports-index.php', [
        'sRootPath' => SystemURLs::getRootPath(),
        'sPageTitle' => gettext('People Reports'),
        'sPageSubtitle' => gettext('Birthdays, anniversaries, volunteers and other people lists with a classification filter'),
        'aBreadcrumbs' => PageHeader::breadcrumbs([
            [gettext('People Reports')],
        ]),
        'links' => $links,
        'cleanupLinks' => $cleanupLinks,
    ]);
}

function getStatusMismatches(Request $request, Response $response): Response
{
    $renderer = new PhpRenderer(__DIR__ . '/../views/');
    $report = new FamilyStatusReportService();

    return $renderer->render($response, 'status-mismatches.php', [
        'sRootPath' => SystemURLs::getRootPath(),
        'sPageTitle' => gettext('Status Mismatches'),
        'sPageSubtitle' => gettext('Families and people whose active status disagrees'),
        'aBreadcrumbs' => PageHeader::breadcrumbs([
            [gettext('People Reports'), '/people/reports'],
            [gettext('Status Mismatches')],
        ]),
        'families' => $report->getActiveFamiliesWithoutActivePeople(),
        'people' => $report->getActivePeopleInInactiveFamilies(),
    ]);
}

function getLettersAndLabels(Request $request, Response $response): Response
{
    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    return $renderer->render($response, 'letters-and-labels.php', [
        'sRootPath' => SystemURLs::getRootPath(),
        'sPageTitle' => gettext('Letters and Mailing Labels'),
        'sPageSubtitle' => gettext('Generate mailing labels and form letters'),
        'aBreadcrumbs' => PageHeader::breadcrumbs([
            [gettext('People Reports'), '/people/reports'],
            [gettext('Letters and Labels')],
        ]),
        'labelType' => (string) ($_COOKIE['labeltype'] ?? ''),
        'labelFont' => (string) ($_COOKIE['labelfont'] ?? ''),
        'labelFontSize' => (string) ($_COOKIE['labelfontsize'] ?? ''),
    ]);
}

/**
 * Directory options, prefilled with this user's last-used choices. `cartdir` limits the
 * directory to the people in the cart.
 */
function getPeopleDirectory(Request $request, Response $response): Response
{
    $query = $request->getQueryParams();
    $cartDirectory = array_key_exists('cartdir', $query);
    $currentUser = AuthenticationManager::getCurrentUser();
    $directoryPrefs = new DirectoryReportPreferences();
    if (isset($query['resetDirectoryOptions'])) {
        $directoryPrefs->clear($currentUser);

        return $response->withStatus(302)->withHeader('Location', SystemURLs::getRootPath() . '/people/reports/directory' . ($cartDirectory ? '?cartdir=M' : ''));
    }

    $classifications = ListOptionQuery::create()->filterById(1)->orderByOptionSequence()->find();
    $familyRoles = ListOptionQuery::create()->filterById(2)->orderByOptionSequence()->find();
    $groups = GroupQuery::create()->orderByName()->find();
    // Only the person custom fields this user may see are offered.
    $customFields = (new CustomFieldService())->getVisiblePersonFields();

    $savedOptions = $directoryPrefs->load($currentUser);
    $aDefaultClasses = $savedOptions !== null
        ? $savedOptions['classifications']
        : (new ClassificationService())->getDirectoryIds();
    $aSelectedGroups = $savedOptions['groups'] ?? [];
    $bExcludeInactiveChecked = $savedOptions !== null ? $savedOptions['excludeInactive'] : true;
    $aDirRoleHead = $savedOptions !== null
        ? $savedOptions['headRoles']
        : explode(',', SystemConfig::getValue('sDirRoleHead'));
    $aDirRoleSpouse = $savedOptions !== null
        ? $savedOptions['spouseRoles']
        : explode(',', SystemConfig::getValue('sDirRoleSpouse'));
    $aDirRoleChild = explode(',', SystemConfig::getValue('sDirRoleChild'));
    $savedShow = $savedOptions['show'] ?? null;
    $savedCustomOrders = $savedOptions !== null ? $savedOptions['customFieldOrders'] : null;

    $showFieldMap = [
        'bDirAddress' => 'address',
        'bDirMailingAddress' => 'mailing',
        'bDirWedding' => 'wedding',
        'bDirBirthday' => 'birthday',
        'bDirFamilyPhone' => 'familyPhone',
        'bDirFamilyWork' => 'familyWork',
        'bDirFamilyCell' => 'familyCell',
        'bDirPersonalPhone' => 'personalPhone',
        'bDirPersonalWork' => 'personalWork',
        'bDirPersonalCell' => 'personalCell',
        'bDirPersonalEmail' => 'personalEmail',
        'bDirPersonalWorkEmail' => 'personalWorkEmail',
        'bDirPhoto' => 'photo',
        'bDirClassification' => 'classification',
    ];

    return (new PhpRenderer(__DIR__ . '/../views/'))->render($response, 'reports/directory.php', [
        'sRootPath' => SystemURLs::getRootPath(),
        'sPageTitle' => gettext('Directory Reports'),
        'sPageSubtitle' => gettext('Generate directory listings and printed materials'),
        'aBreadcrumbs' => PageHeader::breadcrumbs([
            [gettext('People Reports'), '/people/reports'],
            [gettext('Directory Reports')],
        ]),
        'cartDirectory' => $cartDirectory,
        'classifications' => $classifications,
        'familyRoles' => $familyRoles,
        'groups' => $groups,
        'customFields' => $customFields,
        'savedOptions' => $savedOptions,
        'aDefaultClasses' => $aDefaultClasses,
        'aSelectedGroups' => $aSelectedGroups,
        'bExcludeInactiveChecked' => $bExcludeInactiveChecked,
        'aDirRoleHead' => $aDirRoleHead,
        'aDirRoleSpouse' => $aDirRoleSpouse,
        'aDirRoleChild' => $aDirRoleChild,
        'savedShow' => $savedShow,
        'savedCustomOrders' => $savedCustomOrders,
        'showFieldMap' => $showFieldMap,
        'optedOutCount' => DirectoryListingService::optedOutCount(),
    ]);
}

/**
 * The church directory PDF from the options form; the group's staff middleware keeps
 * self-service accounts out.
 */
function postPeopleDirectory(Request $request, Response $response): Response
{
    $post = (array) $request->getParsedBody();
    $cartDirectory = array_key_exists('cartdir', $post);

    $classifications = [];
    foreach ((array) ($post['sDirClassifications'] ?? []) as $classification) {
        // 'int' filtering turns junk into 0, which would quietly select Unassigned.
        $valid = is_scalar($classification) && ctype_digit(trim((string) $classification));
        if (!$valid && !$cartDirectory) {
            return peopleDirectoryBadRequest($response);
        }
        if ($valid) {
            $classifications[] = InputUtils::filterInt($classification);
        }
    }
    // The browser omits an empty multi-select, and no qualifier would print everyone
    // (the cart directory is limited by the cart instead).
    if ($classifications === [] && !$cartDirectory) {
        return peopleDirectoryBadRequest($response);
    }

    $ids = fn (string $key): array => array_values(array_map(
        fn ($value): int => InputUtils::filterInt($value),
        array_filter((array) ($post[$key] ?? []), is_scalar(...))
    ));
    $flag = fn (string $key): bool => isset($post[$key]);

    $show = [
        'address' => $flag('bDirAddress'),
        'mailing' => $flag('bDirAddress') && $flag('bDirMailingAddress'),
        'wedding' => $flag('bDirWedding'),
        'birthday' => $flag('bDirBirthday'),
        'familyPhone' => $flag('bDirFamilyPhone'),
        'familyWork' => $flag('bDirFamilyWork'),
        'familyCell' => $flag('bDirFamilyCell'),
        'personalPhone' => $flag('bDirPersonalPhone'),
        'personalWork' => $flag('bDirPersonalWork'),
        'personalCell' => $flag('bDirPersonalCell'),
        'personalEmail' => $flag('bDirPersonalEmail'),
        'personalWorkEmail' => $flag('bDirPersonalWorkEmail'),
        'photo' => $flag('bDirPhoto'),
        'classification' => $flag('bDirClassification'),
    ];
    $customFieldOrders = [];
    foreach (array_keys($post) as $name) {
        if (preg_match('/^bCustom(\d+)$/', (string) $name, $match) === 1) {
            $customFieldOrders[] = (int) $match[1];
        }
    }

    $text = fn (string $key, int $length = 255): string => mb_substr(trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', is_scalar($post[$key] ?? null) ? (string) $post[$key] : '')), 0, $length);
    $paper = $text('PageSize');
    $rawMemberFlag = array_key_exists('sDirMemberFlag', $post) && is_scalar($post['sDirMemberFlag'])
        ? (string) $post['sDirMemberFlag']
        : DirectoryReportService::DEFAULT_MEMBER_FLAG;
    $memberFlag = mb_substr((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $rawMemberFlag), 0, 20);

    $options = [
        'classifications' => $classifications === [] ? null : $classifications,
        'groups' => $ids('GroupID'),
        'cartIds' => $cartDirectory ? array_map(intval(...), array_filter(explode(',', Cart::getCartIdString()))) : null,
        'excludeInactive' => $flag('bExcludeInactive'),
        'headRoles' => $ids('sDirRoleHead'),
        'spouseRoles' => $ids('sDirRoleSpouse'),
        'show' => $show,
        'customFieldOrders' => $customFieldOrders,
        'memberFlag' => $memberFlag,
    ];
    // Remember DirectoryReportService option keys only (issue #11465); layout/title stay
    // session-ephemeral. Cart directory omits classifications, so it must not overwrite prefs.
    if (!$cartDirectory) {
        try {
            (new DirectoryReportPreferences())->save(AuthenticationManager::getCurrentUser(), $options);
        } catch (\LengthException) {
            // Keep the previously saved preferences, but still generate the directory.
        }
    }

    $pdf = (new DirectoryReportService())->pdf($options, [
        'paper' => in_array($paper, ['letter', 'a4'], true) ? $paper : 'legal',
        'booklet' => $text('sDirLayout') === 'booklet',
        'columns' => InputUtils::filterInt($post['NumCols'] ?? '1') ?: 1,
        'fontSize' => InputUtils::filterInt($post['FSize'] ?? '8') ?: 8,
        'titlePage' => $flag('bDirUseTitlePage'),
        'title' => [
            'name' => $text('sChurchName'),
            'address' => $text('sChurchAddress'),
            'city' => $text('sChurchCity'),
            'state' => $text('sChurchState'),
            'zip' => $text('sChurchZip'),
            'phone' => $text('sChurchPhone'),
            'disclaimer' => $text('sDirectoryDisclaimer', 2000),
        ],
    ]);

    return PdfResponse::create($response, $pdf, 'Directory-' . date(SystemConfig::getValue('sDateFilenameFormat')));
}

function peopleDirectoryBadRequest(Response $response): Response
{
    $response->getBody()->write(gettext('Select at least one classification to include in the directory.'));

    return $response->withStatus(400)->withHeader('Content-Type', 'text/plain; charset=UTF-8');
}

/**
 * @param array<string, mixed> $args
 * @return array{service: PeopleReportService, slug: string, report: array, values: array, missing: string[]}
 */
function resolvePeopleReport(Request $request, array $args): array
{
    $service = new PeopleReportService();
    $slug = (string) $args['slug'];
    $report = $service->getReport($slug);
    if ($report === null) {
        throw new HttpNotFoundException($request, gettext('Report not found'));
    }
    $resolved = $service->resolveParams($slug, $request->getQueryParams());

    return ['service' => $service, 'slug' => $slug, 'report' => $report] + $resolved;
}

function getPeopleReport(Request $request, Response $response, array $args): Response
{
    ['service' => $service, 'slug' => $slug, 'report' => $report, 'values' => $values, 'missing' => $missing] = resolvePeopleReport($request, $args);

    $options = [];
    foreach ($report['params'] as $key => $param) {
        $options[$key] = $service->getOptionsForType($param['type']);
    }

    $attendance = $slug === 'attendance' ? $service->attendance($values) : null;
    $rows = $attendance['rows'] ?? ($missing === [] ? $service->run($slug, $values) : null);
    $reportParams = peopleReportQueryParams($report, $values);

    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    return $renderer->render($response, 'report.php', [
        'sRootPath' => SystemURLs::getRootPath(),
        'sPageTitle' => $report['name'],
        'sPageSubtitle' => $report['description'],
        'aBreadcrumbs' => PageHeader::breadcrumbs([
            [gettext('People Reports'), '/people/reports'],
            [$report['name']],
        ]),
        'slug' => $slug,
        'report' => $report,
        'values' => $values,
        'missing' => $missing,
        'submitted' => $request->getQueryParams() !== [],
        'options' => $options,
        'rows' => $rows,
        'attendance' => $attendance,
        'reportParams' => $reportParams,
        'csvQuery' => http_build_query($reportParams),
    ]);
}

function getPeopleReportCsv(Request $request, Response $response, array $args): Response
{
    ['service' => $service, 'slug' => $slug, 'report' => $report, 'values' => $values, 'missing' => $missing] = resolvePeopleReport($request, $args);

    if (!AuthenticationManager::getCurrentUser()->canExportPeopleLists()) {
        throw new HttpForbiddenException($request, gettext('Access Denied'));
    }

    $rows = $missing === [] ? $service->run($slug, $values) : [];

    $exporter = new CsvExporter();
    $exporter->insertHeaders(array_values($report['columns']));
    foreach ($rows as $row) {
        $line = [];
        foreach (array_keys($report['columns']) as $column) {
            $line[] = (string) ($row[$column] ?? '');
        }
        $exporter->insertRow($line);
    }

    $response->getBody()->write($exporter->getContent());

    return $response
        ->withHeader('Content-Type', 'text/csv; charset=UTF-8')
        ->withHeader('Content-Disposition', 'attachment; filename="people-report-' . $slug . '.csv"')
        ->withHeader('Cache-Control', 'no-store');
}

/**
 * The resolved parameters as query-string values, so the CSV link and the
 * labels run the same report the page shows.
 *
 * @param array<string, mixed> $report
 * @return array<string, mixed>
 */
function peopleReportQueryParams(array $report, array $values): array
{
    $params = [];
    foreach (array_keys($report['params']) as $key) {
        $value = $values[$key] ?? null;
        if ($value === null || $value === [] || $value === false) {
            continue;
        }
        $params[$key] = $value;
    }

    return $params;
}
