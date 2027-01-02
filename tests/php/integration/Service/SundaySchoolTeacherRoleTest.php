<?php

declare(strict_types=1);

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\Authentication\AuthenticationProviders\LocalAuthentication;
use ChurchCRM\Authorization\AuthorizationService;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\model\ChurchCRM\Event;
use ChurchCRM\model\ChurchCRM\EventAudience;
use ChurchCRM\model\ChurchCRM\EventType;
use ChurchCRM\model\ChurchCRM\Group;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\Person2group2roleP2g2r;
use ChurchCRM\model\ChurchCRM\Person2group2roleP2g2rQuery;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\Service\GroupService;
use ChurchCRM\Service\RoleEditorService;
use ChurchCRM\Service\UserRoleService;
use ChurchCRM\Utils\SQLUtils;
use ChurchCRM\Utils\VersionUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'ss_teacher_role_test_' . bin2hex(random_bytes(6));

try {
    $admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $db = new PDO($dsn . ';dbname=' . $schema, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport(APP_ROOT . '/mysql/install/Install.sql', $db);

    $container = Propel::getServiceContainer();
    $container->closeConnections();
    $container->setAdapterClass('default', 'mysql');
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration(['dsn' => $dsn . ';dbname=' . $schema, 'user' => $user, 'password' => $password]);
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    Propel::disableInstancePooling();
    require APP_ROOT . '/ChurchCRM/Config/PropelDatabaseMap.php';
    SystemURLs::init('', ['http://localhost/'], APP_ROOT);
    SystemConfig::init(ConfigQuery::create()->find());
    SystemConfig::setValue('bEnabledSundaySchool', '1');
    SystemConfig::setValue('bEnabledEvents', '1');

    // Seed people and users:
    // 1 = Owner (default install admin)
    // 2 = Sunday School Teacher (builtin role 'sunday-school-teacher')
    // 3 = Office Staff (builtin role 'office-staff')
    // 4 = Legacy V1 bManageGroups user (no roles, usr_ManageGroups = 1)
    // 5 = No-role user
    // 6 = Student / member person
    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_DateEntered) VALUES
        (2, 'Tess', 'Teacher', NOW()),
        (3, 'Ollie', 'Office', NOW()),
        (4, 'Lenny', 'Legacy', NOW()),
        (5, 'Nora', 'NoRole', NOW()),
        (6, 'Sam', 'Student', NOW())");
    $db->exec('CREATE TEMPORARY TABLE user_copy SELECT * FROM user_usr WHERE usr_per_ID = 1');
    $db->exec("UPDATE user_copy SET usr_IsOwner = 0, usr_Admin = 0, usr_ManageGroups = 0, usr_AddRecords = 0, usr_EditRecords = 0, usr_DeleteRecords = 0, usr_Finance = 0, usr_Notes = 0, usr_apiKey = NULL, usr_PortalCalendarToken = NULL");
    foreach ([
        [2, 'tess.teacher', 0],
        [3, 'ollie.office', 0],
        [4, 'lenny.legacy', 1],
        [5, 'nora.norole', 0],
    ] as [$id, $username, $legacyGroups]) {
        $db->exec("UPDATE user_copy SET usr_per_ID = $id, usr_UserName = '$username', usr_ManageGroups = $legacyGroups");
        $db->exec('INSERT INTO user_usr SELECT * FROM user_copy');
    }
    $db->exec("INSERT INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedAt) SELECT 2, rol_ID, NOW() FROM role_rol WHERE rol_Key = 'sunday-school-teacher'");
    $db->exec("INSERT INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedAt) SELECT 3, rol_ID, NOW() FROM role_rol WHERE rol_Key = 'office-staff'");

    $actAs = static function (int $userId): void {
        $session = (new ReflectionClass(LocalAuthentication::class))->newInstanceWithoutConstructor();
        $session->__unserialize(['currentUserId' => $userId, 'authenticated' => true]);
        AuthenticationManager::restoreSessionProvider($session);
    };

    $db->prepare('INSERT INTO version_ver (ver_version, ver_update_start, ver_update_end) VALUES (?, NOW(), NOW())')->execute([VersionUtils::getInstalledVersion()]);
    $db->exec("UPDATE user_usr SET usr_IsOwner = 1 WHERE usr_per_ID = 1");
    $db->exec("INSERT INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedAt) SELECT 1, rol_ID, NOW() FROM role_rol WHERE rol_Key = 'legacy-administrator'");

    // --- 1. Role catalog & Role Editor area checkbox ---
    $roleService = new UserRoleService();
    Assert::contains('sunday-school-teacher', UserRoleService::CHURCH_ROLES);
    Assert::contains('sunday-school-teacher', $roleService->areas(), 'Sunday School access is an area checkbox in the role editor');

    // Create a custom role containing only the sunday-school-teacher area
    $actAs(1);
    $customKey = (new RoleEditorService())->save(UserQuery::create()->findPk(1), null, 'Kids Helper', ['sunday-school-teacher']);
    $customPerms = array_column(AuthorizationService::roleGrants($customKey), 'permission');
    sort($customPerms);
    Assert::same(['sundayschool.events.manage', 'sundayschool.manage'], $customPerms);

    // --- 2. Seed a Sunday School class, a regular group, and events as Owner ---
    $ssClass = new Group();
    $ssClass->makeSundaySchool();
    $ssClass->setName('Grade 3');
    $ssClass->save();
    $ssClassId = (int) $ssClass->getId();

    $otherGroup = new Group();
    $otherGroup->setType(1);
    $otherGroup->setName('Choir');
    $otherGroup->save();
    $otherGroupId = (int) $otherGroup->getId();

    $groupService = new GroupService();
    $groupService->addUserToGroup($otherGroupId, 6, (int) $otherGroup->getDefaultRole());

    $churchEventType = new EventType();
    $churchEventType->setName('Worship Service');
    $churchEventType->setActive(true);
    $churchEventType->save();
    $churchEventTypeId = (int) $churchEventType->getId();

    $otherEvent = new Event();
    $otherEvent->setType($churchEventTypeId);
    $otherEvent->setTitle('Sunday Worship');
    $otherEvent->setStart('2026-12-30 09:00:00');
    $otherEvent->setEnd('2026-12-30 10:30:00');
    $otherEvent->setInActive(0);
    $otherEvent->save();
    $otherEventId = (int) $otherEvent->getId();

    $otherGroupEvent = new Event();
    $otherGroupEvent->setType($churchEventTypeId);
    $otherGroupEvent->setTitle('Choir Rehearsal');
    $otherGroupEvent->setStart('2026-12-30 18:00:00');
    $otherGroupEvent->setEnd('2026-12-30 19:30:00');
    $otherGroupEvent->setInActive(0);
    $otherGroupEvent->save();
    $aud = new EventAudience();
    $aud->setEventId((int) $otherGroupEvent->getId());
    $aud->setGroupId($otherGroupId);
    $aud->save();
    $otherGroupEventId = (int) $otherGroupEvent->getId();

    // Build Slim API app with both group and event routes
    $app = AppFactory::create();
    $app->addRoutingMiddleware();
    require APP_ROOT . '/api/routes/people/people-groups.php';
    require APP_ROOT . '/api/routes/calendar/events.php';
    require APP_ROOT . '/api/routes/people/groups-properties.php';
    require APP_ROOT . '/api/routes/people/groups-form-props.php';
    require APP_ROOT . '/api/routes/calendar/calendar.php';

    // Group pages, behind the same module gate src/groups/index.php registers.
    $pages = AppFactory::create();
    $pages->addRoutingMiddleware();
    $pages->add(new ChurchCRM\Slim\Middleware\Request\Auth\ManageGroupOrSundaySchoolRoleAuthMiddleware());
    {
        $apiApp = $app;
        $app = $pages;
        // The full site header needs a running web installation; these templates stand in for it
        // in the isolated copy, so the test checks whether the route authorized and rendered the page.
        foreach (['group-view.php', 'group-editor.php', 'group-member-role.php'] as $template) {
            file_put_contents(APP_ROOT . '/groups/views/' . $template, '<?php echo "group page";');
        }
        require APP_ROOT . '/groups/routes/view.php';
        require APP_ROOT . '/groups/routes/editor.php';
        require APP_ROOT . '/groups/routes/member-role.php';
        require APP_ROOT . '/groups/routes/properties-form.php';
        require APP_ROOT . '/groups/routes/sundayschool.php';
        require APP_ROOT . '/groups/routes/reports.php';
        $app = $apiApp;
    }
    $page = static function (string $method, string $path, ?array $body = null) use ($pages) {
        $request = (new ServerRequestFactory())->createServerRequest($method, $path);
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }

        $sessionProvider = $_SESSION['AuthenticationProvider'] ?? null;
        try {
            ob_start();
            return $pages->handle($request);
        } finally {
            ob_end_clean();
            if ($sessionProvider !== null) {
                $_SESSION['AuthenticationProvider'] = $sessionProvider;
            }
        }
    };
    $denied = static function ($response): bool {
        return $response->getStatusCode() === 403
            || ($response->getStatusCode() === 302 && str_contains($response->getHeaderLine('Location'), '/system/access-denied'));
    };

    $req = static function (string $method, string $path, ?array $body = null) use ($app) {
        $request = (new ServerRequestFactory())
            ->createServerRequest($method, $path)
            ->withHeader('Accept', 'application/json');
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }

        return $app->handle($request);
    };

    // --- 3. Verify BOTH RBAC modes ('roles-only' and 'both') ---
    foreach (['roles-only', 'both'] as $mode) {
        SystemConfig::setValue('sAuthorizationMode', $mode);

        // Sunday School Teacher: can manage SS class, refused on Choir
        $actAs(2);
        $teacher = UserQuery::create()->findPk(2);
        Assert::false($teacher->isManageGroupsEnabled(), "mode=$mode: teacher lacks groups.manage");
        Assert::true($teacher->canManageSundaySchool(), "mode=$mode: teacher has sundayschool.manage");
        Assert::true($teacher->canManageGroup($ssClass), "mode=$mode: teacher can manage SS class");
        Assert::false($teacher->canManageGroup($otherGroup), "mode=$mode: teacher cannot manage Choir");

        // Office Staff keeps managing every group
        $actAs(3);
        $office = UserQuery::create()->findPk(3);
        Assert::true($office->isManageGroupsEnabled(), "mode=$mode: Office Staff keeps groups.manage");
        Assert::true($office->canManageGroup($ssClass));
        Assert::true($office->canManageGroup($otherGroup));

        // Legacy V1 bManageGroups switch: works in 'both', not in 'roles-only'
        $actAs(4);
        $legacy = UserQuery::create()->findPk(4);
        Assert::same($mode === 'both', $legacy->isManageGroupsEnabled(), "mode=$mode: legacy switch fallback");
        Assert::same($mode === 'both', $legacy->canManageGroup($otherGroup), "mode=$mode: legacy manages Choir");

        // No-role user: management is refused on both; basic reads stay as they were.
        $actAs(5);
        Assert::same(403, $req('GET', '/groups/' . $ssClassId . '/properties')->getStatusCode(), "mode=$mode: no-role refused SS class");
        Assert::same(403, $req('GET', '/groups/' . $otherGroupId . '/properties')->getStatusCode(), "mode=$mode: no-role refused Choir");
        Assert::true($denied($page('GET', '/view/' . $otherGroupId)), "mode=$mode: no-role refused Choir page");
        Assert::same(200, $req('GET', '/groups/' . $otherGroupId)->getStatusCode(), "mode=$mode: no-role keeps basic group read");
    }

    // --- 4. Group operations as Sunday School Teacher ---
    SystemConfig::setValue('sAuthorizationMode', 'roles-only');
    $actAs(2);

    // List and basic API reads stay available to every login, as they are for a login with no role.
    $listRes = $req('GET', '/groups/');
    Assert::same(200, $listRes->getStatusCode());
    $listedIds = array_column(json_decode((string) $listRes->getBody(), true, flags: JSON_THROW_ON_ERROR), 'Id');
    Assert::contains($ssClassId, $listedIds);
    Assert::contains($otherGroupId, $listedIds);
    Assert::same(200, $req('GET', '/groups/' . $otherGroupId)->getStatusCode(), 'basic read of another group is unchanged');

    // Management views: class allowed, Choir refused
    Assert::same(200, $req('GET', '/groups/' . $ssClassId . '/properties')->getStatusCode(), 'view class properties allowed');
    Assert::same(403, $req('GET', '/groups/' . $otherGroupId . '/properties')->getStatusCode(), 'view other group properties refused');
    Assert::same(403, $req('GET', '/groups/' . $otherGroupId . 'x/properties')->getStatusCode(), 'a non-numeric suffix does not bypass the refusal');
    Assert::same(200, $page('GET', '/view/' . $ssClassId)->getStatusCode(), 'view class page allowed');
    Assert::true($denied($page('GET', '/view/' . $otherGroupId)), 'view other group page refused');
    Assert::same(200, $page('GET', '/editor/' . $ssClassId)->getStatusCode(), 'class editor allowed');
    Assert::true($denied($page('GET', '/editor/' . $otherGroupId)), 'other group editor refused');

    // Create: class allowed, non-class refused (API + model)
    $createClassRes = $req('POST', '/groups/', ['groupName' => 'Grade 4', 'isSundaySchool' => true, 'description' => 'Fourth grade']);
    Assert::same(200, $createClassRes->getStatusCode(), 'create class allowed');
    $createdClassId = (int) json_decode((string) $createClassRes->getBody(), true, flags: JSON_THROW_ON_ERROR)['Id'];
    Assert::true($createdClassId > 0);

    Assert::same(403, $req('POST', '/groups/', ['groupName' => 'Committee', 'groupType' => 1])->getStatusCode(), 'create non-class refused');
    Assert::exception(static function (): void {
        $g = new Group();
        $g->setName('Illegal Committee');
        $g->setType(1);
        $g->save();
    }, Exception::class, null, 401);

    // Edit: class allowed, other group refused
    Assert::same(200, $req('POST', '/groups/' . $ssClassId, ['groupName' => 'Grade 3 Updated', 'groupType' => 4, 'description' => 'Updated'])->getStatusCode(), 'edit class allowed');
    Assert::same(403, $req('POST', '/groups/' . $otherGroupId, ['groupName' => 'Choir Hacked', 'groupType' => 1])->getStatusCode(), 'edit other group refused');

    // Change group type: class -> other refused (API + model), other -> class refused (API + model)
    Assert::same(403, $req('POST', '/groups/' . $ssClassId, ['groupName' => 'Grade 3 Updated', 'groupType' => 1])->getStatusCode(), 'turn class into other group refused');
    Assert::same(403, $req('POST', '/groups/' . $otherGroupId, ['groupName' => 'Choir', 'groupType' => 4])->getStatusCode(), 'turn other group into class refused');

    Assert::exception(static function () use ($ssClassId): void {
        $g = GroupQuery::create()->findPk($ssClassId);
        $g->setType(1);
        $g->save();
    }, Exception::class, null, 401);

    Assert::exception(static function () use ($otherGroupId): void {
        $g = GroupQuery::create()->findPk($otherGroupId);
        $g->setType(4);
        $g->save();
    }, Exception::class, null, 401);

    // Add member: class allowed, other group refused (API + GroupService)
    Assert::same(200, $req('POST', '/groups/' . $ssClassId . '/addperson/6', ['RoleID' => 2])->getStatusCode(), 'add member to class allowed');
    Assert::same(403, $req('POST', '/groups/' . $otherGroupId . '/addperson/2', ['RoleID' => 1])->getStatusCode(), 'add member to other group refused');
    Assert::exception(static fn () => $groupService->addUserToGroup($otherGroupId, 2, 1), Exception::class, null, 401);

    // Change member's role: class allowed, other group refused (API + model)
    Assert::same(200, $req('POST', '/groups/' . $ssClassId . '/userRole/6', ['roleID' => 1])->getStatusCode(), 'change role in class allowed');
    Assert::same(403, $req('POST', '/groups/' . $otherGroupId . '/userRole/6', ['roleID' => 1])->getStatusCode(), 'change role in other group refused');
    Assert::exception(static function () use ($otherGroupId): void {
        $m = Person2group2roleP2g2rQuery::create()->filterByGroupId($otherGroupId)->filterByPersonId(6)->findOne();
        $m->setRoleId(1);
        $m->save();
    }, Exception::class, null, 401);

    // Remove member: class allowed, other group refused (API + GroupService)
    Assert::same(200, $req('DELETE', '/groups/' . $ssClassId . '/removeperson/6')->getStatusCode(), 'remove member from class allowed');
    Assert::same(403, $req('DELETE', '/groups/' . $otherGroupId . '/removeperson/6')->getStatusCode(), 'remove member from other group refused');
    Assert::exception(static fn () => $groupService->removeUserFromGroup($otherGroupId, 6), Exception::class, null, 401);

    // Delete group: other group refused (API + GroupService), class allowed
    Assert::same(403, $req('DELETE', '/groups/' . $otherGroupId)->getStatusCode(), 'delete other group refused');
    Assert::exception(static fn () => $groupService->deleteGroup(GroupQuery::create()->findPk($otherGroupId), Propel::getWriteConnection('default')), Exception::class, null, 401);
    Assert::same(200, $req('DELETE', '/groups/' . $createdClassId)->getStatusCode(), 'delete class allowed');

    // Re-add student 6 to Grade 3 so checkin-all has a student
    Assert::same(200, $req('POST', '/groups/' . $ssClassId . '/addperson/6', ['RoleID' => 2])->getStatusCode());

    // --- 5. Event & Check-in/Check-out operations as Sunday School Teacher ---
    // Create class event via quick-create (allowed) vs non-class group (refused)
    $quickOk = $req('POST', '/events/quick-create', ['groupId' => $ssClassId, 'date' => '2026-12-30']);
    Assert::same(200, $quickOk->getStatusCode(), 'quick-create class event allowed');
    $quickEventId = (int) json_decode((string) $quickOk->getBody(), true, flags: JSON_THROW_ON_ERROR)['eventId'];
    Assert::true($quickEventId > 0);

    Assert::same(403, $req('POST', '/events/quick-create', ['groupId' => $otherGroupId, 'date' => '2026-12-30'])->getStatusCode(), 'quick-create non-class group event refused');
    Assert::same(403, $req('POST', '/events/quick-create', ['eventTypeId' => $churchEventTypeId, 'date' => '2026-12-30'])->getStatusCode(), 'quick-create non-class type event refused');

    // Create class event via POST /events/ (allowed) vs non-class event (refused)
    $createEvOk = $req('POST', '/events/', [
        'Title' => 'Grade 3 Class',
        'Type' => $churchEventTypeId,
        'Start' => '2026-12-31 09:00:00',
        'End' => '2026-12-31 10:00:00',
        'PinnedCalendars' => [],
        'LinkedGroupId' => $ssClassId,
    ]);
    Assert::same(200, $createEvOk->getStatusCode(), 'create class event allowed');
    $classEventId = (int) json_decode((string) $createEvOk->getBody(), true, flags: JSON_THROW_ON_ERROR)['eventId'];
    Assert::true($classEventId > 0);

    Assert::same(403, $req('POST', '/events/', [
        'Title' => 'General Service',
        'Type' => $churchEventTypeId,
        'Start' => '2026-12-31 11:00:00',
        'End' => '2026-12-31 12:00:00',
        'PinnedCalendars' => [],
    ])->getStatusCode(), 'create unlinked event refused');

    Assert::same(403, $req('POST', '/events/', [
        'Title' => 'Choir Practice',
        'Type' => $churchEventTypeId,
        'Start' => '2026-12-31 18:00:00',
        'End' => '2026-12-31 19:00:00',
        'PinnedCalendars' => [],
        'LinkedGroupId' => $otherGroupId,
    ])->getStatusCode(), 'create non-class group event refused');

    // Edit: class event allowed, detaching from class refused, other events refused
    Assert::same(200, $req('POST', '/events/' . $classEventId, ['Title' => 'Grade 3 Class Updated'])->getStatusCode(), 'edit class event allowed');
    Assert::same(403, $req('POST', '/events/' . $classEventId, ['LinkedGroupId' => $otherGroupId])->getStatusCode(), 'reassign class event to non-class refused');
    Assert::same(403, $req('POST', '/events/' . $classEventId, ['LinkedGroupId' => 0])->getStatusCode(), 'detach class event from class refused');
    Assert::same(403, $req('POST', '/events/' . $otherEventId, ['Title' => 'Hacked Worship'])->getStatusCode(), 'edit other event refused');
    Assert::same(403, $req('POST', '/events/' . $otherGroupEventId, ['Title' => 'Hacked Choir'])->getStatusCode(), 'edit other group event refused');

    // Check-in / Check-out / Check-in-all / Check-out-all: class event allowed, other events refused
    Assert::same(200, $req('POST', '/events/' . $classEventId . '/checkin', ['personId' => 6])->getStatusCode(), 'checkin class event allowed');
    Assert::same(200, $req('POST', '/events/' . $classEventId . '/checkout', ['personId' => 6])->getStatusCode(), 'checkout class event allowed');
    Assert::same(200, $req('POST', '/events/' . $classEventId . '/checkin-all')->getStatusCode(), 'checkin-all class event allowed');
    Assert::same(200, $req('POST', '/events/' . $classEventId . '/checkout-all')->getStatusCode(), 'checkout-all class event allowed');

    Assert::same(403, $req('POST', '/events/' . $otherEventId . '/checkin', ['personId' => 6])->getStatusCode(), 'checkin other event refused');
    Assert::same(403, $req('POST', '/events/' . $otherEventId . '/checkout', ['personId' => 6])->getStatusCode(), 'checkout other event refused');
    Assert::same(403, $req('POST', '/events/' . $otherEventId . '/checkin-all')->getStatusCode(), 'checkin-all other event refused');
    Assert::same(403, $req('POST', '/events/' . $otherEventId . '/checkout-all')->getStatusCode(), 'checkout-all other event refused');
    Assert::same(403, $req('POST', '/events/' . $otherGroupEventId . '/checkin', ['personId' => 6])->getStatusCode(), 'checkin other group event refused');

    // Delete: other events refused, class event allowed
    Assert::same(403, $req('DELETE', '/events/' . $otherEventId)->getStatusCode(), 'delete other event refused');
    Assert::same(403, $req('DELETE', '/events/' . $otherGroupEventId)->getStatusCode(), 'delete other group event refused');
    Assert::same(200, $req('DELETE', '/events/' . $classEventId)->getStatusCode(), 'delete class event allowed');
    Assert::same(200, $req('DELETE', '/events/' . $quickEventId)->getStatusCode(), 'delete quick-created class event allowed');
    // --- 6. Review fixes: church-wide email export, report links, ministry-owned class events, class field lists ---
    // league/csv marks Writer::createFromStream() deprecated; that notice is not what this test checks.
    set_error_handler(static fn (int $severity): bool => $severity === E_DEPRECATED || $severity === E_USER_DEPRECATED, E_DEPRECATED | E_USER_DEPRECATED);
    $actAs(2);
    Assert::same(403, $req('GET', '/groups/sundayschool/export/email')->getStatusCode(), 'teacher cannot export the church-wide email list');
    $actAs(3);
    Assert::same(200, $req('GET', '/groups/sundayschool/export/email')->getStatusCode(), 'Office Staff keeps the email export');
    $actAs(4);
    SystemConfig::setValue('sAuthorizationMode', 'both');
    Assert::same(200, $req('GET', '/groups/sundayschool/export/email')->getStatusCode(), 'legacy Manage Groups keeps the email export in Both mode');
    SystemConfig::setValue('sAuthorizationMode', 'roles-only');

    // Report links on the Sunday School pages follow the Manage Groups gate of their routes.
    $renderPage = static function (string $path) use ($pages): string {
        $sessionProvider = $_SESSION['AuthenticationProvider'] ?? null;
        try {
            ob_start();
            $response = $pages->handle((new ServerRequestFactory())->createServerRequest('GET', $path));
            return $response->getStatusCode() . ' ' . $response->getHeaderLine('Location') . "
" . $response->getBody() . ob_get_clean();
        } finally {
            if (ob_get_level() > 0) {
                ob_end_clean();
            }
            if ($sessionProvider !== null) {
                $_SESSION['AuthenticationProvider'] = $sessionProvider;
            }
        }
    };
    $actAs(2);
    Assert::true($denied($page('GET', '/reports/photo-book')), 'teacher is refused the photo book route');
    $teacherDashboard = $renderPage('/sundayschool/dashboard');
    Assert::contains('Quick Actions', $teacherDashboard, 'teacher dashboard renders');
    Assert::notContains('reports/photo-book', $teacherDashboard, 'teacher dashboard hides Photo Book');
    Assert::notContains('export/email', $teacherDashboard, 'teacher dashboard hides Email Export');
    Assert::notContains('href="' . SystemURLs::getRootPath() . '/groups/reports"', $teacherDashboard, 'teacher dashboard hides Group Directory');
    $teacherClass = $renderPage('/sundayschool/class/' . $ssClassId);
    Assert::contains('reportClassList', $teacherClass, 'teacher class view renders and keeps Class List');
    Assert::notContains('reportPhotoBook', $teacherClass, 'teacher class view hides Photo Book');
    Assert::notContains('action="' . SystemURLs::getRootPath() . '/groups/reports"', $teacherClass, 'teacher class view hides Group Directory');
    $actAs(3);
    $officeDashboard = $renderPage('/sundayschool/dashboard');
    Assert::contains('reports/photo-book', $officeDashboard, 'Office Staff dashboard keeps Photo Book');
    Assert::contains('export/email', $officeDashboard, 'Office Staff dashboard keeps Email Export');
    Assert::contains('/groups/reports"', $officeDashboard, 'Office Staff dashboard keeps Group Directory');
    $officeClass = $renderPage('/sundayschool/class/' . $ssClassId);
    Assert::contains('reportPhotoBook', $officeClass, 'Office Staff class view keeps Photo Book');

    // A ministry-owned class event: a teacher may save it while the ministry stays the same.
    $db->exec("INSERT INTO volunteer_ministry_vmin (vmin_Name, vmin_CreatedDate) VALUES ('Children', NOW())");
    $ministryId = (int) $db->lastInsertId();
    $actAs(1);
    $ministryEvent = $req('POST', '/events/', [
        'Title' => 'Grade 3 Ministry Class',
        'Type' => $churchEventTypeId,
        'Start' => '2027-01-03 09:00:00',
        'End' => '2027-01-03 10:00:00',
        'PinnedCalendars' => [],
        'LinkedGroupId' => $ssClassId,
    ]);
    Assert::same(200, $ministryEvent->getStatusCode());
    $ministryEventId = (int) json_decode((string) $ministryEvent->getBody(), true, flags: JSON_THROW_ON_ERROR)['eventId'];
    $db->exec("UPDATE events_event SET event_ministry_id = $ministryId WHERE event_id = $ministryEventId");
    $actAs(2);
    Assert::same(200, $req('POST', '/events/' . $ministryEventId, ['Title' => 'Grade 3 Ministry Class Updated'])->getStatusCode(), 'teacher saves a ministry-owned class event without changing the ministry');
    Assert::same(200, $req('POST', '/events/' . $ministryEventId, ['Title' => 'Grade 3 Ministry Class Again', 'MinistryId' => $ministryId])->getStatusCode(), 'teacher saves a ministry-owned class event sending the unchanged ministry');
    Assert::same('Grade 3 Ministry Class Again', (string) $db->query("SELECT event_title FROM events_event WHERE event_id = $ministryEventId")->fetchColumn());
    Assert::same($ministryId, (int) $db->query("SELECT event_ministry_id FROM events_event WHERE event_id = $ministryEventId")->fetchColumn(), 'the ministry stays on the event');
    Assert::same(403, $req('POST', '/events/' . $ministryEventId, ['Title' => 'Cleared', 'MinistryId' => 0])->getStatusCode(), 'teacher cannot clear the ministry');

    // Class field lists: a submitted Special value cannot repoint a type 12 field at a shared list.
    $db->exec("UPDATE group_grp SET grp_hasSpecialProps = 1 WHERE grp_ID = $ssClassId");
    $db->exec("CREATE TABLE IF NOT EXISTS groupprop_$ssClassId (per_ID mediumint(8) unsigned NOT NULL, c1 mediumint(8) unsigned DEFAULT NULL, c2 varchar(50) DEFAULT NULL, PRIMARY KEY (per_ID)) ENGINE=InnoDB");
    $db->exec("INSERT INTO list_lst (lst_ID, lst_OptionID, lst_OptionSequence, lst_OptionName) VALUES (9100, 1, 1, 'Bus'), (9100, 2, 2, 'Walk')");
    $db->exec("INSERT INTO groupprop_master (grp_ID, prop_ID, prop_Field, prop_Name, type_ID, prop_Special) VALUES ($ssClassId, 1, 'c1', 'Travel', 12, 9100), ($ssClassId, 2, 'c2', 'Leader', 9, $ssClassId)");
    $specialOf = static fn (int $propId): int => (int) $db->query("SELECT prop_Special FROM groupprop_master WHERE grp_ID = $ssClassId AND prop_ID = $propId")->fetchColumn();
    $page('POST', '/' . $ssClassId . '/properties/form', ['SaveChanges' => '1', '1name' => 'Travel', '1desc' => '', '1special' => '3', '2name' => 'Leader', '2desc' => '', '2special' => (string) $otherGroupId]);
    Assert::same(9100, $specialOf(1), 'type 12 field keeps its allocated list ID');
    Assert::same($otherGroupId, $specialOf(2), 'type 9 field still takes the submitted group');

    // Deleting that field after pointing it at the group-type list must not remove the group types.
    $db->exec("UPDATE groupprop_master SET prop_Special = 3 WHERE grp_ID = $ssClassId AND prop_ID = 1");
    $groupTypes = (int) $db->query('SELECT COUNT(*) FROM list_lst WHERE lst_ID = 3')->fetchColumn();
    $del = $req('DELETE', '/groups/' . $ssClassId . '/formprops/1', ['field' => 'c1']);
    Assert::same(200, $del->getStatusCode(), 'teacher deletes a class field');
    Assert::same($groupTypes, (int) $db->query('SELECT COUNT(*) FROM list_lst WHERE lst_ID = 3')->fetchColumn(), 'group types survive the class field delete');

    // --- 7. Calendar picker offers the church calendars a teacher may pin class events to ---
    $actAs(1);
    $ssType = new EventType();
    $ssType->setName('Sunday School Lesson');
    $ssType->setActive(true);
    $ssType->setGroupId($ssClassId);
    $ssType->save();
    $ssTypeId = (int) $ssType->getId();

    $db->exec("INSERT INTO calendars (name) VALUES ('Church Calendar')");
    $churchCalendarId = (int) $db->lastInsertId();
    $db->exec("INSERT INTO calendars (name, ministry_id) VALUES ('Children Ministry Calendar', $ministryId)");
    $ministryCalendarId = (int) $db->lastInsertId();

    $pinnable = static function (string $query) use ($req): array {
        $res = $req('GET', '/calendars/pinnable' . $query);
        Assert::same(200, $res->getStatusCode(), 'calendar picker responds');
        return json_decode((string) $res->getBody(), true, flags: JSON_THROW_ON_ERROR)['calendarIds'];
    };

    foreach (['roles-only', 'both'] as $mode) {
        SystemConfig::setValue('sAuthorizationMode', $mode);
        $actAs(2);
        $ids = $pinnable("?linkedGroupId=$ssClassId&eventTypeId=$churchEventTypeId");
        Assert::contains($churchCalendarId, $ids, "mode=$mode: teacher is offered church calendars for a class event");
        Assert::false(in_array($ministryCalendarId, $ids, true), "mode=$mode: teacher is not offered a ministry calendar");
        Assert::contains($churchCalendarId, $pinnable("?linkedGroupId=0&eventTypeId=$ssTypeId"), "mode=$mode: Sunday School event type offers church calendars");
        Assert::same([], $pinnable("?linkedGroupId=$otherGroupId&eventTypeId=$ssTypeId"), "mode=$mode: no extra calendars for another group");
        Assert::same([], $pinnable("?linkedGroupId=0&eventTypeId=$churchEventTypeId"), "mode=$mode: no extra calendars for a general event");
        Assert::same([], $pinnable(''), "mode=$mode: picker without event context is unchanged");
        Assert::contains($churchCalendarId, $pinnable("?ministryId=$ministryId&eventId=$ministryEventId&linkedGroupId=$ssClassId&eventTypeId=$churchEventTypeId"), "mode=$mode: existing ministry-owned class event offers church calendars");
        Assert::same([], $pinnable("?ministryId=$ministryId&linkedGroupId=$ssClassId&eventTypeId=$churchEventTypeId"), "mode=$mode: new event in an unmanaged ministry offers no church calendars");

        $actAs(5);
        Assert::same([], $pinnable("?linkedGroupId=$ssClassId&eventTypeId=$ssTypeId"), "mode=$mode: no-role user gets no extra calendars");
        $actAs(1);
        $ownerIds = $pinnable("?linkedGroupId=$ssClassId&eventTypeId=$ssTypeId");
        Assert::contains($churchCalendarId, $ownerIds);
        Assert::contains($ministryCalendarId, $ownerIds);
    }
    SystemConfig::setValue('sAuthorizationMode', 'roles-only');

    $actAs(2);
    $pinned = $req('POST', '/events/', [
        'Title' => 'Grade 3 Pinned Class',
        'Type' => $churchEventTypeId,
        'Start' => '2027-01-10 09:00:00',
        'End' => '2027-01-10 10:00:00',
        'PinnedCalendars' => [$churchCalendarId],
        'LinkedGroupId' => $ssClassId,
    ]);
    Assert::same(200, $pinned->getStatusCode(), 'teacher can pin a class event to the church calendar the picker offered');
    $refusedPin = $req('POST', '/events/', [
        'Title' => 'Grade 3 Ministry Pin',
        'Type' => $churchEventTypeId,
        'Start' => '2027-01-10 09:00:00',
        'End' => '2027-01-10 10:00:00',
        'PinnedCalendars' => [$ministryCalendarId],
        'LinkedGroupId' => $ssClassId,
    ]);
    Assert::same(403, $refusedPin->getStatusCode(), 'teacher still cannot pin to a ministry calendar');

} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
