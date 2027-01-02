<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Authorization\AuthorizationService;
use ChurchCRM\Authorization\CustomRoles;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Service\AccessHistoryService;
use ChurchCRM\Service\OwnerService;
use ChurchCRM\Service\RoleEditorService;
use ChurchCRM\Service\UserRoleService;
use ChurchCRM\Service\UserService;
use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;
use Slim\Routing\RouteCollectorProxy;
use Slim\Views\PhpRenderer;

$app->group('/system', function (RouteCollectorProxy $group): void {
    // Users & Roles dashboard
    $group->get('/access', function (Request $request, Response $response): Response {
        $userService = new UserService();
        $roleService = new UserRoleService();
        $holders = array_count_values(array_merge([], ...array_values($roleService->rolesByUser())));

        return (new PhpRenderer(__DIR__ . '/../views/'))->render($response, 'access.php', [
            'sRootPath' => SystemURLs::getRootPath(),
            'sPageTitle' => gettext('Users & Roles'),
            'sPageSubtitle' => gettext('Who can sign in, what each role allows, and how access is decided'),
            'aBreadcrumbs' => PageHeader::breadcrumbs([
                [gettext('Admin'), '/admin/'],
                [gettext('Users & Roles')],
            ]),
            'sPageHeaderButtons' => PageHeader::buttons([
                ['label' => gettext('Users'), 'url' => '/admin/system/users', 'icon' => 'fa-users'],
                ['label' => gettext('Access History'), 'url' => '/admin/system/access/history', 'icon' => 'fa-clock-rotate-left'],
                ['label' => gettext('Security Settings'), 'url' => '/admin/settings#securitySettings', 'icon' => 'fa-shield-halved'],
                ['label' => gettext('New Role'), 'url' => '/admin/system/roles/new', 'icon' => 'fa-plus'],
                ['label' => gettext('Add User'), 'url' => '/admin/system/users/new', 'icon' => 'fa-user-plus', 'class' => 'btn-primary'],
            ]),
            'csrfToken' => CSRFUtils::generateToken(),
            'owner' => (new OwnerService())->current(),
            'mayChooseOwner' => (new OwnerService())->mayChoose(AuthenticationManager::getCurrentUser()),
            'userStats' => $userService->getUserStats(),
            'roles' => ['owner' => UserRoleService::ownerRole()] + $roleService->offered(array_keys($holders)),
            'holders' => ['owner' => (new OwnerService())->current() === null ? 0 : 1] + $holders,
            'legacySwitchCount' => count($userService->getLegacySwitchUserIds()),
            'legacyLogins' => $userService->getLoginsRelyingOnLegacyPermissions(),
            'legacyHonored' => (new AuthorizationService())->legacyFallbackEnabled(),
        ]);
    });

    $group->get('/access/history', function (Request $request, Response $response): Response {
        $query = $request->getQueryParams();
        $action = $query['action'] ?? '';
        $action = is_string($action) && mb_strlen($action) <= 32 ? $action : '';
        $positiveInt = ['options' => ['min_range' => 1, 'max_range' => 2147483647]];
        $actorId = filter_var($query['actor'] ?? null, FILTER_VALIDATE_INT, $positiveInt) ?: 0;
        $page = filter_var($query['page'] ?? null, FILTER_VALIDATE_INT, $positiveInt) ?: 1;
        $history = (new AccessHistoryService())->history(AuthenticationManager::getCurrentUser(), $action, $actorId, $page);

        return (new PhpRenderer(__DIR__ . '/../views/'))->render($response->withHeader('Cache-Control', 'private, no-store'), 'access-history.php', $history + [
            'sPageTitle' => gettext('Access History'),
            'sPageSubtitle' => gettext('See who changed access or read someone else’s private note'),
            'aBreadcrumbs' => PageHeader::breadcrumbs([
                [gettext('Admin'), '/admin/'],
                [gettext('Users & Roles'), '/admin/system/access'],
                [gettext('Access History')],
            ]),
            'action' => $action,
            'actorId' => $actorId,
            'page' => $page,
        ]);
    });

    $group->get('/owner', 'adminChooseOwner');
    $group->post('/owner', 'adminChooseOwner')->add(new CSRFMiddleware('choose_owner'));
    $group->get('/access/migrate', 'adminMoveToRoles');
    $group->post('/access/migrate', 'adminMoveToRoles')->add(new CSRFMiddleware('role_migration'));

    $group->get('/roles', fn (Request $request, Response $response): Response => renderRoles($response));
    $group->post('/roles/{key}/{change:enable|disable}', function (Request $request, Response $response, array $args): Response {
        try {
            (new RoleEditorService())->setDisabled(AuthenticationManager::getCurrentUser(), $args['key'], $args['change'] === 'disable');
        } catch (RuntimeException $e) {
            return renderRoles($response, $e->getMessage());
        }

        return SlimUtils::renderRedirect($response, SystemURLs::getRootPath() . '/admin/system/roles');
    })->add(new CSRFMiddleware('role_status'));

    $group->get('/roles/new', 'adminRoleEditor');
    $group->post('/roles/new', 'adminRoleEditor')->add(new CSRFMiddleware('role_editor'));
    $group->get('/roles/{key:custom-[0-9a-f]+}/edit', 'adminRoleEditor');
    $group->post('/roles/{key:custom-[0-9a-f]+}/edit', 'adminRoleEditor')->add(new CSRFMiddleware('role_editor'));
    $group->post('/roles/{key:custom-[0-9a-f]+}/delete', function (Request $request, Response $response, array $args): Response {
        try {
            (new RoleEditorService())->delete(AuthenticationManager::getCurrentUser(), $args['key']);
        } catch (RuntimeException $e) {
            if (!isset(CustomRoles::all()[$args['key']])) {
                throw new HttpNotFoundException($request, gettext('Role not found'));
            }

            return renderRoleEditor($response, $args['key'], CustomRoles::all()[$args['key']]['name'], (new UserRoleService())->areasOf($args['key']), $e->getMessage());
        }

        return SlimUtils::renderRedirect($response, SystemURLs::getRootPath() . '/admin/system/roles');
    })->add(new CSRFMiddleware('role_editor'));
});

/** Chooses the Owner, or lets the Owner hand it over. */
function adminChooseOwner(Request $request, Response $response): Response
{
    $ownerService = new OwnerService();
    $actor = AuthenticationManager::getCurrentUser();
    $back = SystemURLs::getRootPath() . '/admin/system/access';
    if (!$ownerService->mayChoose($actor)) {
        return SlimUtils::renderRedirect($response, $back);
    }

    $error = '';
    $selected = 0;
    if ($request->getMethod() === 'POST') {
        $body = (array) $request->getParsedBody();
        $selected = is_scalar($body['owner'] ?? null) ? (int) $body['owner'] : 0;
        try {
            $ownerService->choose($actor, $selected, is_string($body['password'] ?? null) ? $body['password'] : '');

            return SlimUtils::renderRedirect($response, $back);
        } catch (RuntimeException $e) {
            $error = $e->getMessage();
        }
    }

    $owner = $ownerService->current();

    return (new PhpRenderer(__DIR__ . '/../views/'))->render($response, 'choose-owner.php', [
        'sRootPath' => SystemURLs::getRootPath(),
        'sPageTitle' => $owner === null ? gettext('Choose the Owner') : gettext('Change the Owner'),
        'sPageSubtitle' => gettext('The one person who can do everything'),
        'aBreadcrumbs' => PageHeader::breadcrumbs([
            [gettext('Admin'), '/admin/'],
            [gettext('Users & Roles'), '/admin/system/access'],
            [gettext('Owner')],
        ]),
        'owner' => $owner,
        'needsPassword' => !$ownerService->isVacant(),
        'candidates' => $ownerService->candidates(),
        'actorId' => (int) $actor->getId(),
        'selected' => $selected,
        'sErrorText' => $error,
    ]);
}

/** Lists logins that still have permission switches, and swaps the chosen ones for roles. `?user=<id>` lists one. */
function adminMoveToRoles(Request $request, Response $response): Response
{
    $userService = new UserService();
    $authorization = new AuthorizationService();
    $actor = AuthenticationManager::getCurrentUser();
    $honored = $authorization->legacyFallbackEnabled();
    $url = SystemURLs::getRootPath() . '/admin/system/access/migrate';
    $ids = $honored ? $userService->getLegacySwitchUserIds() : [];
    $errors = [];

    if ($request->getMethod() === 'POST') {
        $body = (array) $request->getParsedBody();
        $submitted = $body['users'] ?? [];
        $confirmed = is_array($body['confirmed'] ?? null) ? $body['confirmed'] : [];
        $chosen = array_intersect($ids, is_array($submitted) ? array_map(intval(...), $submitted) : []);
        $moved = 0;
        foreach ($chosen as $id) {
            $user = UserQuery::create()->findPk($id);
            try {
                $userService->moveToRoles($actor, $user, array_values(array_filter(explode(',', (string) ($confirmed[$id] ?? '')))));
                $moved++;
            } catch (RuntimeException $e) {
                $errors[] = $user->getUserName() . ': ' . $e->getMessage();
            }
        }
        if ($errors === [] && $moved > 0) {
            return SlimUtils::renderRedirect($response, $url . '?moved=' . $moved);
        }
        if ($errors === []) {
            $errors[] = gettext('Choose at least one person.');
        }
        $ids = $userService->getLegacySwitchUserIds();
    }

    $query = $request->getQueryParams();
    $only = (int) ($query['user'] ?? 0);
    $roleService = new UserRoleService();
    $catalog = $roleService->catalog();
    $names = static fn (array $keys): array => array_map(static fn (string $key): string => $catalog[$key]['name'], $keys);
    $people = [];
    foreach (UserQuery::create()->filterByPersonId($only > 0 ? array_intersect($ids, [$only]) : $ids)->orderByUserName()->find() as $user) {
        $switches = $authorization->legacySwitchRoleKeys($user);
        $suggestion = $roleService->suggestion($authorization->assignedRoleKeys($user), $switches);
        $people[] = [
            'id' => (int) $user->getId(),
            'name' => $user->getFullName(),
            'userName' => $user->getUserName(),
            'isYou' => (int) $user->getId() === (int) $actor->getId(),
            'old' => $names($switches),
            'roleKeys' => $suggestion['roles'],
            'roles' => $names($suggestion['roles']),
            'gains' => $suggestion['gains'],
            'losses' => $suggestion['losses'],
        ];
    }

    return (new PhpRenderer(__DIR__ . '/../views/'))->render($response, 'move-to-roles.php', [
        'sRootPath' => SystemURLs::getRootPath(),
        'sPageTitle' => gettext('Move to roles'),
        'sPageSubtitle' => gettext('Choose who to move from old permissions to a role'),
        'aBreadcrumbs' => PageHeader::breadcrumbs([
            [gettext('Admin'), '/admin/'],
            [gettext('Users & Roles'), '/admin/system/access'],
            [gettext('Move to roles')],
        ]),
        'people' => $people,
        'remaining' => count($ids),
        'honored' => $honored,
        'moved' => (int) ($query['moved'] ?? 0),
        'errors' => $errors,
    ]);
}

/**
 * Create (no key) or edit a custom role. `?from=<key>` starts a new role with another role's access.
 *
 * @param array<string, string> $args
 */
function adminRoleEditor(Request $request, Response $response, array $args): Response
{
    $key = $args['key'] ?? null;
    if ($key !== null && !isset(CustomRoles::all()[$key])) {
        throw new HttpNotFoundException($request, gettext('Role not found'));
    }
    $roleService = new UserRoleService();
    if ($request->getMethod() !== 'POST') {
        $from = $key ?? (string) ($request->getQueryParams()['from'] ?? '');

        return renderRoleEditor($response, $key, $key === null ? '' : CustomRoles::all()[$key]['name'], $roleService->areasOf($from));
    }

    $body = (array) $request->getParsedBody();
    $name = is_string($body['name'] ?? null) ? $body['name'] : '';
    $areas = $roleService->selection($body['roles'] ?? []);
    try {
        (new RoleEditorService())->save(AuthenticationManager::getCurrentUser(), $key, $name, $areas);
    } catch (RuntimeException $e) {
        return renderRoleEditor($response, $key, $name, $areas, $e->getMessage());
    }

    return SlimUtils::renderRedirect($response, SystemURLs::getRootPath() . '/admin/system/roles');
}

/** @param list<string> $selected access areas ticked on the form */
function renderRoleEditor(Response $response, ?string $key, string $name, array $selected, string $error = ''): Response
{
    $roleService = new UserRoleService();
    $actor = AuthenticationManager::getCurrentUser();
    $title = $key === null ? gettext('New Role') : gettext('Edit Role');

    return (new PhpRenderer(__DIR__ . '/../views/'))->render($response, 'role-editor.php', [
        'sRootPath' => SystemURLs::getRootPath(),
        'sPageTitle' => $title,
        'sPageSubtitle' => gettext('Name the role and choose what it allows'),
        'aBreadcrumbs' => PageHeader::breadcrumbs([
            [gettext('Admin'), '/admin/'],
            [gettext('Users & Roles'), '/admin/system/access'],
            [gettext('Roles'), '/admin/system/roles'],
            [$title],
        ]),
        'roleKey' => $key,
        'roleName' => $name,
        'holders' => $key === null ? 0 : count(array_filter($roleService->rolesByUser(), static fn (array $keys): bool => in_array($key, $keys, true))),
        'refusal' => $roleService->editRefusal($actor, $key),
        'roleGroups' => $roleService->areaCards($actor, $key, $selected),
        'preview' => $roleService->preview(null, $selected, [], accessAreas: true),
        'sErrorText' => $error,
    ]);
}

function renderRoles(Response $response, string $error = ''): Response
{
    $roleService = new UserRoleService();
    $actor = AuthenticationManager::getCurrentUser();
    $holders = array_count_values(array_merge([], ...array_values($roleService->rolesByUser())));
    $ownerService = new OwnerService();
    $customRoles = [];
    $disabledRoles = [];
    $builtinRoles = [UserRoleService::ownerRole() + [
        'key' => 'owner',
        'custom' => false,
        'holders' => $ownerService->current() === null ? 0 : 1,
        'permissions' => [gettext('Everything')],
        'copyable' => false,
        'changeable' => false,
    ]];
    foreach ($roleService->offered(array_keys($holders)) as $key => $role) {
        $custom = isset(CustomRoles::all()[$key]);
        $row = $role + [
            'key' => $key,
            'custom' => $custom,
            'holders' => $holders[$key] ?? 0,
            'permissions' => $roleService->permissionsOf($key),
            'copyable' => $roleService->areasOf($key) !== [] && !in_array($key, ['administrator', 'legacy-administrator'], true),
            'changeable' => $roleService->editRefusal($actor, $key) === null,
        ];
        match (true) {
            $role['disabled'] => $disabledRoles[] = $row,
            $custom => $customRoles[] = $row,
            default => $builtinRoles[] = $row,
        };
    }

    return (new PhpRenderer(__DIR__ . '/../views/'))->render($response, 'roles.php', [
        'sRootPath' => SystemURLs::getRootPath(),
        'sPageTitle' => gettext('Roles'),
        'sPageSubtitle' => gettext('A role is a job, not a person. Someone with several roles gets everything each of them allows.'),
        'aBreadcrumbs' => PageHeader::breadcrumbs([
            [gettext('Admin'), '/admin/'],
            [gettext('Users & Roles'), '/admin/system/access'],
            [gettext('Roles')],
        ]),
        'sPageHeaderButtons' => PageHeader::buttons($roleService->editRefusal($actor, null) !== null ? [] : [
            ['label' => gettext('Users'), 'url' => '/admin/system/users', 'icon' => 'fa-users'],
            ['label' => gettext('New Role'), 'url' => '/admin/system/roles/new', 'icon' => 'fa-plus', 'class' => 'btn-primary'],
        ]),
        'customRoles' => $customRoles,
        'builtinRoles' => $builtinRoles,
        'disabledRoles' => $disabledRoles,
        'sErrorText' => $error,
        'mayChooseOwner' => $ownerService->mayChoose($actor),
        'canCreate' => $roleService->editRefusal($actor, null) === null,
    ]);
}
