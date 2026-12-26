<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\FamilyQuery;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\Service\CustomFieldService;
use ChurchCRM\Service\GradeService;
use ChurchCRM\Service\PersonCreateService;
use ChurchCRM\Slim\Middleware\Request\Auth\AddRecordsRoleAuthMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\CustomFieldUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Routing\RouteCollectorProxy;
use Slim\Views\PhpRenderer;

$app->group('/person', function (RouteCollectorProxy $group): void {
    $group->get('/not-found', 'viewPersonNotFound');
    $group->get('/wizard', 'viewPersonWizard')->add(AddRecordsRoleAuthMiddleware::class);
});

function viewPersonNotFound(Request $request, Response $response, array $args): Response
{
    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    $pageArgs = [
        'sRootPath'  => SystemURLs::getRootPath(),
        'memberType' => 'Person',
        'id'         => SlimUtils::getURIParamInt($request, 'id'),
    ];

    return $renderer->render($response, 'not-found-view.php', $pageArgs);
}

/**
 * The guided Add Person wizard: name and contact, family and role, classification, group
 * assignments and custom fields, saved together by POST /api/persons. ?familyId= starts it
 * on that family.
 */
function viewPersonWizard(Request $request, Response $response, array $args): Response
{
    $renderer = new PhpRenderer(__DIR__ . '/../views/');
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

    $family = null;
    $familyId = InputUtils::filterInt($request->getQueryParams()['familyId'] ?? 0);
    if ($familyId > 0) {
        $found = FamilyQuery::create()->findPk($familyId);
        if ($found !== null) {
            $family = ['id' => (int) $found->getId(), 'name' => $found->getName(), 'label' => $found->toSearchArray()['displayName'] . ' (#' . $found->getId() . ')' . ($found->isActive() ? '' : ' (' . gettext('Inactive') . ')')];
        }
    }

    $pageArgs = [
        'sRootPath' => SystemURLs::getRootPath(),
        'sPageTitle' => gettext('Add New Person'),
        'sPageSubtitle' => gettext('Add one person step by step'),
        'aBreadcrumbs' => PageHeader::breadcrumbs([
            [gettext('People'), '/people/dashboard'],
            [gettext('Add New Person')],
        ]),
        'customFields' => (new CustomFieldService())->getVisiblePersonFields(),
        'fullEditorUrl' => '/people/person/new' . ($family !== null ? '?familyId=' . $family['id'] : ''),
        'wizardConfig' => [
            'familyRoles' => $options(PersonCreateService::FAMILY_ROLE_LIST),
            'classifications' => $options(PersonCreateService::CLASSIFICATION_LIST),
            'grades' => $grades,
            'groups' => $groups,
            'family' => $family,
            'formats' => CustomFieldUtils::wizardFormats(),
            'csrfToken' => CSRFUtils::generateToken('person_wizard'),
        ],
    ];

    return $renderer->render($response, 'person-wizard.php', $pageArgs);
}
