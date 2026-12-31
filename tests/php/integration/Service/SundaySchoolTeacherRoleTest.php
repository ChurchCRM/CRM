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

    $db->prepare('INSERT INTO version_ver (ver_version, ver_update_start, ver_update_end) VALUES (?, NOW(), NOW())')->execute([\ChurchCRM\Utils\VersionUtils::getInstalledVersion()]);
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
            || ($response->getStatusCode() === 302 && str_contains($response->getHeaderLine('Location'), '/v2/access-denied'));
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
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
