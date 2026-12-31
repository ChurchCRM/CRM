<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Authorization\PeopleSettingsAccess;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\DashboardLandingService;
use ChurchCRM\Service\PropertyService;
use ChurchCRM\model\ChurchCRM\PropertyQuery;
use ChurchCRM\model\ChurchCRM\PropertyTypeQuery;
use ChurchCRM\model\ChurchCRM\RecordPropertyQuery;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\Middleware\Request\Auth\AdminRoleAuthMiddleware;
use ChurchCRM\Slim\Middleware\Request\Auth\PeopleSettingsRoleAuthMiddleware;
use ChurchCRM\Utils\RedirectUtils;
use ChurchCRM\Slim\SlimUtils;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;
use Slim\Views\PhpRenderer;

// Property lists (assignment list + type admin list). Person and family property lists open to
// people.settings.manage (#14933); group properties and property types stay with administrators.
$app->group('/properties', function (RouteCollectorProxy $group): void {
    $group->get('/types', 'listPropertyTypes')->add(AdminRoleAuthMiddleware::class);
    $group->get('/types/{class:[pfg]}', 'listPropertyTypes')->add(AdminRoleAuthMiddleware::class);
    $group->get('/{type:[pf]}', 'listProperties')->add(PeopleSettingsRoleAuthMiddleware::class);
    $group->get('/{type:g}', 'listProperties')->add(AdminRoleAuthMiddleware::class);
    // Delete action as API
    $group->delete('/types/{id:[0-9]+}', 'deletePropertyType')
        ->add(new CSRFMiddleware('property_type_delete'))
        ->add(AdminRoleAuthMiddleware::class);
});

/**
 * @param array<string, mixed> $args
 */
function listProperties(Request $request, Response $response, array $args): Response
{
    $sType = $args['type'] ?? 'p';
    $currentUser = AuthenticationManager::getCurrentUser();
    if ($sType === 'g') {
        AuthenticationManager::redirectHomeIfNotAdmin();
    } elseif (!PeopleSettingsAccess::canManage($currentUser)) {
        RedirectUtils::securityRedirect(PeopleSettingsAccess::PERMISSION);
    }

    switch ($sType) {
        case 'p':
            $sTypeName = gettext('Person');
            $sRecordType = 'person';
            $sTypeIcon = 'fa-person-half-dress';
            break;
        case 'f':
            $sTypeName = gettext('Family');
            $sRecordType = 'family';
            $sTypeIcon = 'fa-people-roof';
            break;
        case 'g':
            $sTypeName = gettext('Group');
            $sRecordType = 'group';
            $sTypeIcon = 'fa-user-group';
            break;
        default:
            return SlimUtils::renderRedirect($response, DashboardLandingService::urlFor(AuthenticationManager::getCurrentUser()));
    }

    // ORM query instead of raw SQL
    $properties = PropertyQuery::create()
        ->filterByProClass($sType)
        ->joinWithPropertyType()
        ->usePropertyTypeQuery()
            ->orderByPrtName()
        ->endUse()
        ->orderByProName()
        ->find();

    $counts = [];
    $countRows = RecordPropertyQuery::create()
        ->withColumn('COUNT(*)', 'RecordCount')
        ->groupByPropertyId()
        ->select(['PropertyId', 'RecordCount'])
        ->find();
    foreach ($countRows as $row) {
        $counts[(int) $row['PropertyId']] = (int) $row['RecordCount'];
    }

    $groups = [];
    foreach ($properties as $prop) {
        $prt = $prop->getPropertyType();
        $prtId = $prt->getPrtId();
        $groups[$prtId] ??= [
            'name' => $prt->getPrtName(),
            'properties' => [],
        ];
        $groups[$prtId]['properties'][] = [
            'pro_ID' => $prop->getProId(),
            'pro_Name' => $prop->getProName(),
            'pro_Description' => $prop->getProDescription(),
            'pro_Prompt' => $prop->getProPrompt(),
            'count' => $counts[$prop->getProId()] ?? 0,
        ];
    }

    $renderer = new PhpRenderer(__DIR__ . '/../views/');
    $pageArgs = [
        'sRootPath' => SystemURLs::getRootPath(),
        'sType' => $sType,
        'isAdmin' => $currentUser->isAdmin(),
        'sTypeName' => $sTypeName,
        'sRecordType' => $sRecordType,
        'sTypeIcon' => $sTypeIcon,
        'groups' => $groups,
        'propertyTypes' => PropertyService::getTypes($sType),
        'sPageTitle' => $sTypeName . ' ' . gettext('Property List'),
        'sPageSubtitle' => gettext('Define custom properties that can be assigned to') . ' ' . strtolower($sTypeName) . ' ' . gettext('records'),
    ];

    return $renderer->render($response, 'property-list.php', $pageArgs);
}

/**
 * @param array<string, mixed> $args
 */
function listPropertyTypes(Request $request, Response $response, array $args): Response
{
    AuthenticationManager::redirectHomeIfNotAdmin();

    $filterClass = $args['class'] ?? ($request->getQueryParams()['class'] ?? '');
    if ($filterClass !== '' && !in_array($filterClass, ['p', 'f', 'g'], true)) {
        $filterClass = '';
    }

    $query = PropertyTypeQuery::create()->orderByPrtClass()->orderByPrtName();
    if ($filterClass !== '') {
        $query->filterByPrtClass($filterClass);
    }

    $propertyTypes = $query->find();
    $propertyTypeIds = [];
    foreach ($propertyTypes as $propertyType) {
        $propertyTypeIds[] = (int) $propertyType->getPrtId();
    }
    $usageCounts = PropertyService::getTypeUsageCounts($propertyTypeIds);

    $types = [];
    foreach ($propertyTypes as $pt) {
        $counts = $usageCounts[$pt->getPrtId()] ?? ['properties' => 0, 'assignments' => 0];
        $types[] = [
            'id' => $pt->getPrtId(),
            'class' => $pt->getPrtClass(),
            'name' => $pt->getPrtName(),
            'properties' => $counts['properties'],
            'assignments' => $counts['assignments'],
        ];
    }

    $renderer = new PhpRenderer(__DIR__ . '/../views/');
    $pageArgs = [
        'sRootPath' => SystemURLs::getRootPath(),
        'filterClass' => $filterClass,
        'types' => $types,
        'sPageTitle' => gettext('Property Type List'),
        'sPageSubtitle' => gettext('Manage person, family, and group property types'),
    ];

    return $renderer->render($response, 'property-type-list.php', $pageArgs);
}

/**
 * @param array<string, mixed> $args
 */
function deletePropertyType(Request $request, Response $response, array $args): Response
{
    AuthenticationManager::redirectHomeIfNotAdmin();

    $id = (int) $args['id'];
    $pt = PropertyTypeQuery::create()->findPk($id);
    if ($pt === null) {
        return SlimUtils::renderErrorJSON($response, gettext('Property type not found'), [], 404);
    }

    // Cascade: delete record-property mappings, then properties, then the type (matches legacy)
    $propertyIds = PropertyQuery::create()->filterByProPrtId($id)->select(['ProId'])->find()->toArray();
    if (!empty($propertyIds)) {
        RecordPropertyQuery::create()->filterByPropertyId($propertyIds)->delete();
    }
    PropertyQuery::create()->filterByProPrtId($id)->delete();
    $pt->delete();

    return SlimUtils::renderJSON($response, ['success' => true]);
}
