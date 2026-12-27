<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Bootstrapper;
use ChurchCRM\data\Countries;
use ChurchCRM\dto\PeopleCustomField;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\FamilyCustomMasterQuery;
use ChurchCRM\model\ChurchCRM\FamilyCustomQuery;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\Map\PledgeTableMap;
use ChurchCRM\model\ChurchCRM\PledgeQuery;
use ChurchCRM\model\ChurchCRM\PropertyQuery;
use ChurchCRM\Service\AddressSuggestionService;
use ChurchCRM\model\ChurchCRM\RecordPropertyQuery;
use ChurchCRM\Service\CustomFieldService;
use ChurchCRM\Service\FamilyCreateService;
use ChurchCRM\Service\FinancialService;
use ChurchCRM\Service\GradeService;
use ChurchCRM\Service\PersonSignInService;
use ChurchCRM\Service\PropertyService;
use ChurchCRM\Service\TimelineService;
use ChurchCRM\Slim\Middleware\Request\Auth\AddRecordsRoleAuthMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\AddressDefaults;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\FiscalYearUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\view\PageHeader;
use Propel\Runtime\ActiveQuery\Criteria;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;
use Slim\Views\PhpRenderer;

$app->group('/family', function (RouteCollectorProxy $group): void {
    $group->get('/not-found', 'viewFamilyNotFound');
    $group->get('/wizard', 'viewFamilyWizard')->add(AddRecordsRoleAuthMiddleware::class);
    $group->get('/{id:[0-9]+}', 'viewFamily');
    $group->get('/', 'listFamilies');
    $group->get('', 'listFamilies');
});

/**
 * List families with filtering options (active, inactive, by city/state, geocoded status).
 *
 * @param Request $request HTTP request
 * @param Response $response HTTP response
 * @param array $args Route arguments
 * @return Response Rendered family list page
 */
function listFamilies(Request $request, Response $response, array $args): Response
{
    $renderer = new PhpRenderer(__DIR__ . '/../views/');
    $sMode = 'Active';

    $queryParams = $request->getQueryParams();

    $familyActiveStatus = 'active';
    if (!empty($queryParams['mode'])) {
        $modeVal = strtolower(InputUtils::sanitizeText($queryParams['mode']));
        if ($modeVal === 'inactive') {
            $familyActiveStatus = 'inactive';
        } elseif ($modeVal === 'all') {
            $familyActiveStatus = 'all';
        } else {
            $familyActiveStatus = 'active';
        }
    }
    if (isset($queryParams['familyActiveStatus'])) {
        $familyActiveStatus = strtolower(InputUtils::sanitizeText($queryParams['familyActiveStatus']));
    } elseif (isset($queryParams['active'])) {
        $familyActiveStatus = ($queryParams['active'] === '0' || $queryParams['active'] === 'false') ? 'inactive' : 'active';
    }

    $filterCity = '';
    if (!empty($queryParams['City'])) {
        $filterCity = InputUtils::sanitizeText($queryParams['City']);
    }

    $filterState = '';
    if (!empty($queryParams['State'])) {
        $filterState = InputUtils::sanitizeText($queryParams['State']);
    }

    $filterGeocoded = '';
    if (!empty($queryParams['geocoded'])) {
        $filterGeocoded = InputUtils::sanitizeText($queryParams['geocoded']);
    }

    $filterPropertyId = 0;
    $filterPropertyName = '';
    if (isset($queryParams['Property'])) {
        $property = PropertyQuery::create()
            ->filterByProClass('f')
            ->findOneByProId(InputUtils::filterInt($queryParams['Property']));
        if ($property !== null) {
            $filterPropertyId = $property->getProId();
            $filterPropertyName = $property->getProName();
        }
    }

    $familiesQuery = FamilyQuery::create()->orderByName();

    if ($familyActiveStatus === 'active') {
        $familiesQuery->filterByDateDeactivated(null);
        $sMode = 'Active';
    } elseif ($familyActiveStatus === 'inactive') {
        $familiesQuery->filterByDateDeactivated(null, Criteria::ISNOTNULL);
        $sMode = 'Inactive';
    } else {
        $sMode = 'All';
    }

    if ($filterCity !== '') {
        $familiesQuery->filterByCity('%' . str_replace('\\', '\\\\', $filterCity) . '%', Criteria::LIKE);
        $sMode = $sMode . ' - ' . $filterCity;
    }

    if ($filterState !== '') {
        $familiesQuery->filterByState('%' . str_replace('\\', '\\\\', $filterState) . '%', Criteria::LIKE);
        $sMode = $sMode . ' - ' . $filterState;
    }

    if ($filterGeocoded === 'unverified') {
        $familiesQuery->filterByAddress1('', Criteria::NOT_EQUAL);
        $familiesQuery->where('(family_fam.fam_Latitude IS NULL OR family_fam.fam_Latitude = 0) OR (family_fam.fam_Longitude IS NULL OR family_fam.fam_Longitude = 0)');
        $sMode = $sMode . ' - ' . gettext('Unverified Addresses');
    }

    if ($filterPropertyId !== 0) {
        $familiesQuery->filterById(
            RecordPropertyQuery::create()
                ->filterByPropertyId($filterPropertyId)
                ->select(['RecordId'])
                ->find()
                ->toArray(),
            Criteria::IN
        );
        $sMode = $sMode . ' - ' . $filterPropertyName;
    }

    $families = $familiesQuery->find();
    Family::loadPhotoGuids($families);
    $pageArgs = [
        'sMode' => $sMode,
        'sRootPath' => SystemURLs::getRootPath(),
        'sPageTitle' => gettext('Families'),
        'sPageSubtitle' => gettext('Browse and search all families in your congregation'),
        'aBreadcrumbs' => PageHeader::breadcrumbs([
            [gettext('People'), '/people/dashboard'],
            [gettext('Families')],
        ]),
        'families' => $families,
        'filterCity' => $filterCity,
        'filterState' => $filterState,
        'filterGeocoded' => $filterGeocoded,
        'filterPropertyId' => $filterPropertyId,
        'filterPropertyName' => $filterPropertyName,
        'familyActiveStatus' => $familyActiveStatus,
    ];

    return $renderer->render($response, 'family-list.php', $pageArgs);
}

/**
 * The guided Add Family wizard: family details, address, members, group assignments,
 * properties, custom fields and a first note, saved together by POST /api/families.
 */
function viewFamilyWizard(Request $request, Response $response, array $args): Response
{
    $renderer = new PhpRenderer(__DIR__ . '/../views/');
    $moneyLocale = is_array($GLOBALS['aLocaleInfo'] ?? null) ? $GLOBALS['aLocaleInfo'] : [];
    $user = AuthenticationManager::getCurrentUser();

    $options = static fn (int $listId): array => array_map(
        static fn ($option): array => ['id' => (int) $option->getOptionId(), 'name' => $option->getOptionName()],
        iterator_to_array(ListOptionQuery::create()->filterById($listId)->orderByOptionSequence()->find())
    );

    $groups = [];
    if ($user->isManageGroupsEnabled()) {
        foreach (GroupQuery::create()->filterByActive(true)->orderByName()->find() as $group) {
            $groups[] = [
                'id' => (int) $group->getId(),
                'name' => $group->getName(),
                'defaultRoleId' => (int) $group->getDefaultRole(),
                'roles' => $options((int) $group->getRoleListId()),
            ];
        }
    }

    $grades = [];
    foreach (GradeService::names() as $gradeId => $gradeName) {
        $grades[] = ['id' => (int) $gradeId, 'name' => $gradeName];
    }

    $pageArgs = [
        'sRootPath' => SystemURLs::getRootPath(),
        'sPageTitle' => gettext('Add New Family'),
        'sPageSubtitle' => gettext('Add a household and its members step by step'),
        'aBreadcrumbs' => PageHeader::breadcrumbs([
            [gettext('People'), '/people/dashboard'],
            [gettext('Families'), '/people/family'],
            [gettext('Add New Family')],
        ]),
        'familyProperties' => $user->isEditRecordsEnabled()
            ? PropertyQuery::create()->filterByProClass(PropertyService::CLASS_FAMILY)->orderByProName()->find()
            : [],
        'customFields' => (new CustomFieldService())->getVisibleFamilyFields(),
        'canAddNotes' => $user->isNotesEnabled(),
        'wizardConfig' => [
            'familyRoles' => $options(FamilyCreateService::FAMILY_ROLE_LIST),
            'classifications' => $options(FamilyCreateService::CLASSIFICATION_LIST),
            'grades' => $grades,
            'groups' => $groups,
            'headRoleId' => (int) SystemConfig::getValue('sDirRoleHead'),
            'spouseRoleId' => (int) SystemConfig::getValue('sDirRoleSpouse'),
            'childRoleId' => (int) SystemConfig::getValue('sDirRoleChild'),
            'defaults' => [
                'city' => AddressDefaults::city(),
                'state' => AddressDefaults::state(),
                'zip' => AddressDefaults::zip(),
                'country' => Countries::toISO(AddressDefaults::country()),
            ],
            'formats' => [
                'date' => DateTimeUtils::datePickerFormat(),
                'dateLocale' => str_replace('_', '-', Bootstrapper::churchLocale()),
                'currencySymbol' => SystemConfig::getValue('sCurrencySymbol'),
                'currencyPosition' => SystemConfig::getValue('sCurrencyPosition'),
                // Display separators come from the currency settings, as in CurrencyFormatter.
                'currencyThousandsSeparator' => (string) SystemConfig::getValue('sThousandsSeparator'),
                'currencyDecimalSeparator' => (string) SystemConfig::getValue('sDecimalSeparator'),
                // Save parses money with localeconv (CustomFieldUtils::parseMoney), not the currency display separators.
                'thousandsSeparator' => (string) ($moneyLocale['mon_thousands_sep'] ?? ''),
                'decimalPoint' => (string) ($moneyLocale['mon_decimal_point'] ?? '.'),
                'moneyGrouping' => $moneyLocale['mon_grouping'] ?? [],
            ],
            'csrfToken' => CSRFUtils::generateToken('family_wizard'),
        ],
    ];

    return $renderer->render($response, 'family-wizard.php', $pageArgs);
}

/**
 * Display a "family not found" error page for an invalid family ID.
 *
 * @param Request $request HTTP request
 * @param Response $response HTTP response
 * @param array $args Route arguments
 * @return Response Rendered error page
 */
function viewFamilyNotFound(Request $request, Response $response, array $args): Response
{
    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    $pageArgs = [
        'sRootPath' => SystemURLs::getRootPath(),
        'memberType' => 'Family',
        'id' => SlimUtils::getURIParamInt($request, 'id'),
    ];

    return $renderer->render($response, 'not-found-view.php', $pageArgs);
}

/**
 * Display the family profile page with custom fields, timeline, properties, and finance options.
 *
 * @param Request $request HTTP request
 * @param Response $response HTTP response
 * @param array<string, mixed> $args Route arguments (id = family ID)
 * @return Response Rendered family profile page or redirect if not found
 */
function viewFamily(Request $request, Response $response, array $args): Response
{
    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    $familyId = (int)$args['id'];
    $family = FamilyQuery::create()->findPk($familyId);

    if (empty($family)) {
        return SlimUtils::renderRedirect($response, SystemURLs::getRootPath() . '/people/family/not-found?id=' . $familyId);
    }

    $timelineService = new TimelineService();

    $allFamilyProperties = PropertyQuery::create()->findByProClass('f');

    $allFamilyCustomFields = FamilyCustomMasterQuery::create()->find();

    $rawQry = FamilyCustomQuery::create();
    foreach ($allFamilyCustomFields as $customfield) {
        $rawQry->addAsColumn(str_replace(['.', '(', ')'], '', $customfield->getField()), $customfield->getField());
    }
    $appFamilyCustomFields = $rawQry->findOneByFamId($familyId);

    $familyCustom = [];
    $customFieldService = new CustomFieldService();
    if ($appFamilyCustomFields) {
        foreach ($allFamilyCustomFields as $customfield) {
            if ($customFieldService->canView($customfield->getFieldSecurity())) {
                $value = $appFamilyCustomFields->getVirtualColumn($customfield->getField());
                if (!empty($value)) {
                    $item = new PeopleCustomField($customfield, $value);
                    $familyCustom[] = $item;
                }
            }
        }
    }

    $pageArgs = [
        'sRootPath' => SystemURLs::getRootPath(),
        'sPageTitle' => gettext('Family') . ': ' . InputUtils::escapeHTML($family->getName()),
        'sPageSubtitle' => gettext('View family details, members, and timeline'),
        'aBreadcrumbs' => PageHeader::breadcrumbs([
            [gettext('People'), '/people/dashboard'],
            [gettext('Families'), '/people/family'],
            [InputUtils::escapeHTML($family->getName())],
        ]),
        'family' => $family,
        'familyTimeline' => $timelineService->getForFamily($family->getId()),
        'allFamilyProperties' => $allFamilyProperties,
        'familyCustom' => $familyCustom,
        'currentFY'           => FinancialService::formatFiscalYear(FiscalYearUtils::getCurrentFiscalYearId()),
        'currentFYId'          => FiscalYearUtils::getCurrentFiscalYearId(),
        'familyAvailableFyids' => (function () use ($familyId): array {
            // Distinct FYID values for this family's pledge/payment history, newest first.
            // Used to render server-side FY filter pills on the Pledges & Payments card,
            // which is only ever shown to finance-enabled users — skip the query
            // entirely for everyone else rather than running it on every family
            // profile view (one of the most frequently loaded pages) for data
            // that's never used.
            if (!AuthenticationManager::getCurrentUser()->isFinanceEnabled()) {
                return [];
            }
            $fyids = PledgeQuery::create()
                ->filterByFamId($familyId)
                ->addAsColumn('FyId', PledgeTableMap::COL_PLG_FYID)
                ->select(['FyId'])
                ->distinct()
                ->find()
                ->toArray();
            $unique = array_unique(array_map(intval(...), array_filter($fyids, fn($v): bool => $v !== null && $v !== 0)));
            rsort($unique);
            return $unique;
        })(),
        'taxYears' => [],
    ];

    if (AuthenticationManager::getCurrentUser()->isEditRecordsEnabled()) {
        $pageArgs['addressSuggestion'] = (new AddressSuggestionService())->pendingFor($family);
        $pageArgs['addressSuggestionToken'] = CSRFUtils::generateToken();
    }

    // Sign-in status under each member, for staff who edit records
    if (AuthenticationManager::getCurrentUser()->isEditRecordsEnabled() && SystemConfig::getBooleanValue('bMemberSignIn')) {
        $pageArgs['portalSignInStatuses'] = (new PersonSignInService())->statusesFor($family->getPeople());
    }

    if (AuthenticationManager::getCurrentUser()->isFinanceEnabled()) {
        $finService = new FinancialService();
        $maxTaxYears = SystemConfig::getIntValue('iMaxTaxYears');
        $pageArgs['taxYears'] = $finService->getFamilyPaymentYears($familyId, $maxTaxYears > 0 ? $maxTaxYears : 0);
    }

    // PageInit.php (required by view.php) took the previous request's message out of the session.
    global $sGlobalMessage, $sGlobalMessageClass;
    $pageArgs['sGlobalMessage'] = $sGlobalMessage ?? '';
    $pageArgs['sGlobalMessageClass'] = $sGlobalMessageClass ?? 'success';

    return $renderer->render($response, 'family-view.php', $pageArgs);
}
