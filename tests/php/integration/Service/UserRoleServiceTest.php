<?php

declare(strict_types=1);

use ChurchCRM\Authorization\AuthorizationService;
use ChurchCRM\Authorization\CustomRoles;
use ChurchCRM\Authorization\PermissionRegistry;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\model\ChurchCRM\UserQuery;
use ChurchCRM\model\ChurchCRM\Map\PersonTableMap;
use ChurchCRM\Service\RoleEditorService;
use ChurchCRM\Service\UserRoleService;
use ChurchCRM\Service\UserService;
use ChurchCRM\Utils\SQLUtils;
use ChurchCRM\Utils\VersionUtils;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'user_role_service_test_' . bin2hex(random_bytes(6));

try {
    $admin->exec("CREATE DATABASE `$schema`");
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
    SystemConfig::setValue('sAuthorizationMode', 'both');
    $db->exec('UPDATE user_usr SET usr_Admin = 1');
    $db->exec("INSERT INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedAt) SELECT 1, rol_ID, NOW() FROM role_rol WHERE rol_Key IN ('legacy-administrator', 'email')");

    $db->prepare('INSERT INTO version_ver (ver_version, ver_update_start, ver_update_end) VALUES (?, NOW(), NOW())')->execute([VersionUtils::getInstalledVersion()]);
    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_DateEntered) VALUES (2, 'Pat', 'Places', NOW()), (3, 'Cory', 'Core', NOW())");
    // An administrator with no Owner, as in an upgraded church.
    $db->exec('UPDATE user_usr SET usr_IsOwner = 0');
    $db->exec('CREATE TEMPORARY TABLE user_copy SELECT * FROM user_usr WHERE usr_per_ID = 1');
    $db->exec("UPDATE user_copy SET usr_per_ID = 2, usr_UserName = 'pat.places', usr_Admin = 0, usr_Notes = 1, usr_apiKey = NULL, usr_PortalCalendarToken = NULL");
    $db->exec('INSERT INTO user_usr SELECT * FROM user_copy');
    $db->exec("UPDATE user_copy SET usr_per_ID = 3, usr_UserName = 'cory.core', usr_Notes = 0");
    $db->exec('INSERT INTO user_usr SELECT * FROM user_copy');

    $con = Propel::getWriteConnection('default');
    // MariaDB 11.6.2+ has this on by default: a locking read of a row changed since the snapshot fails.
    if ($con->query("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'")->fetch() !== false) {
        $con->exec('SET SESSION innodb_snapshot_isolation = ON');
    }
    $user = static fn (int $id) => UserQuery::create()->findPk($id);
    $audit = static fn (int $subject): array => $db->query("SELECT rau_Action, rau_Detail FROM role_audit_rau WHERE rau_Subject_usr_ID = $subject ORDER BY rau_ID")->fetchAll(PDO::FETCH_NUM);
    $service = new UserRoleService();

    $changes = $service->saveRoles($user(1), $user(2), ['pastor', 'office-staff'], null, $con);
    Assert::same(['office-staff', 'pastor'], $changes['added'], 'roles are added in catalog order');
    Assert::same([], $changes['legacyRemoved'], 'a null legacy list keeps every switch');
    $service->saveRoles($user(1), $user(2), [], ['notes'], $con);
    $service->saveRoles($user(1), $user(2), [], [], $con);

    $rows = $audit(2);
    Assert::same(['role.assigned', 'role.assigned', 'role.revoked', 'role.revoked', 'legacy.revoked'], array_column($rows, 0));
    Assert::same(
        ['office-staff', 'pastor', 'office-staff', 'pastor', 'notes'],
        array_map(static fn (array $row): string => json_decode((string) $row[1], true)['role'], $rows),
        'each detail is the JSON object for the role',
    );

    $service->saveRoles($user(1), $user(3), ['administrator'], null, $con);
    $core = $user(3);
    $checker = new UserRoleService();
    Assert::null($checker->refusal($core, $user(2)));
    Assert::same('You cannot change your own roles.', $checker->refusal($core, $core));
    $con->beginTransaction();
    Assert::same(
        ['administrator', 'pastor', 'finance-manager'],
        $checker->saveRoles($core, $user(2), ['administrator', 'pastor', 'finance-manager'], null, $con)['added'],
        'an administrator gives roles they do not hold, finance and administrator included',
    );
    $con->rollBack();
    foreach (['groups.manage', 'legacy-administrator'] as $piece) {
        Assert::exception(
            static fn () => $con->transaction(fn (): array => (new UserRoleService())->saveRoles($user(1), $user(2), [$piece], null, $con)),
            RuntimeException::class,
            '%a%: This cannot be given on its own. Make a role that includes it.',
        );
    }

    $preview = $checker->preview(null, ['ministries.manage-mine'], [], accessAreas: true);
    $rows = array_merge(...array_column($preview, 'rows'));
    $byKey = array_column($rows, null, 'key');
    Assert::true($byKey['ministries.access']['allowed']);
    Assert::false($byKey['ministries.manage']['allowed'], 'the coordinator scope needs ministries');
    Assert::false(isset($byKey['ministries.settings.manage']));
    Assert::false(isset($byKey['groups.manage']), 'a permission the roles do not give is left out');

    // The actor's role is revoked on another connection between the preflight and the save.
    // Both caches still show it, so only a fresh read can refuse.
    $request = new UserRoleService();
    $actor = $user(3);
    $request->assertAllowed($actor, $user(2), ['office-staff']);
    $db->exec("DELETE uro FROM user_role_uro uro JOIN role_rol ON rol_ID = uro_rol_ID WHERE uro_usr_ID = 3 AND rol_Key = 'administrator'");
    $before = $audit(2);
    Assert::exception(static fn () => $con->transaction(fn () => $request->saveRoles($actor, $user(2), ['office-staff'], null, $con)), RuntimeException::class, 'Office Staff: You cannot give roles.');
    Assert::same($before, $audit(2), 'nothing is written');

    // Removing only a switch names no role, and still needs roles.assign. Nothing to change needs none.
    $db->exec('UPDATE user_usr SET usr_Notes = 1 WHERE usr_per_ID = 2');
    $service->saveRoles($user(1), $user(3), ['administrator'], null, $con);
    $request = new UserRoleService();
    $actor = $user(3);
    $request->assertAllowed($actor, $user(2), []);
    $db->exec('DELETE FROM user_role_uro WHERE uro_usr_ID = 3');
    $before = $audit(2);
    Assert::same([], $request->saveRoles($actor, $user(2), [], null, $con)['legacyRemoved'], 'a save that changes nothing succeeds');
    // The same request may not go on to write the account: the actor is no longer an administrator.
    Assert::exception(static fn () => $request->assertAdministrator($actor), RuntimeException::class, 'User must be an Admin');
    $service->assertAdministrator($user(1));
    Assert::exception(static fn () => $con->transaction(fn () => $request->saveRoles($actor, $user(2), [], [], $con)), RuntimeException::class, 'Notes: Read and Write: You cannot give roles.');
    Assert::same($before, $audit(2));

    // Any administrator may remove a switch, the administrator one included.
    $db->exec('UPDATE user_usr SET usr_Admin = 1 WHERE usr_per_ID = 2');
    $db->exec("INSERT INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedAt) SELECT 3, rol_ID, NOW() FROM role_rol WHERE rol_Key = 'administrator'");
    $keep = ['notes'];
    $con->beginTransaction();
    Assert::same(['legacy-administrator'], (new UserRoleService())->saveRoles($user(3), $user(2), [], $keep, $con)['legacyRemoved']);
    $con->rollBack();
    $db->exec('DELETE FROM user_role_uro WHERE uro_usr_ID = 3');
    $db->exec('UPDATE user_usr SET usr_Admin = 0 WHERE usr_per_ID = 2');

    // The editor writes switches from what is committed under the lock, never from what the request loaded.
    $switches = static fn (): array => $db->query(
        "SELECT usr_Notes, usr_AddRecords, (SELECT COUNT(*) FROM userconfig_ucfg WHERE ucfg_per_id = 2 AND ucfg_permission = 'TRUE' AND ucfg_name IN ('bAddEvent', 'bEmailMailto')) FROM user_usr WHERE usr_per_ID = 2",
    )->fetch(PDO::FETCH_NUM);
    $db->exec('UPDATE user_usr SET usr_Notes = 1, usr_AddRecords = 0 WHERE usr_per_ID = 2');
    $db->exec("DELETE FROM userconfig_ucfg WHERE ucfg_per_id = 2");
    $db->exec("INSERT INTO userconfig_ucfg (ucfg_per_id, ucfg_id, ucfg_name, ucfg_value, ucfg_type, ucfg_tooltip, ucfg_permission, ucfg_cat) SELECT 2, ucfg_id, ucfg_name, ucfg_value, ucfg_type, ucfg_tooltip, 'TRUE', ucfg_cat FROM userconfig_default WHERE ucfg_name = 'bAddEvent'");
    // Pooled, as in a web request: the save must not reuse the rows loaded here.
    Propel::enableInstancePooling();
    $loaded = $user(2);
    Assert::true((bool) $loaded->getNotes());
    $loaded->getUserConfigs();
    $kept = ['notes', 'events.add'];
    // Meanwhile another connection revokes two switches and turns one on.
    $db->exec('UPDATE user_usr SET usr_Notes = 0, usr_AddRecords = 1 WHERE usr_per_ID = 2');
    $db->exec("UPDATE userconfig_ucfg SET ucfg_permission = 'FALSE' WHERE ucfg_per_id = 2");
    $users = new UserService();
    $changes = $con->transaction(fn () => $users->saveEditorChanges(new UserRoleService(), $user(1), $loaded, 'pat.places', [], $kept, [], ['10' => 'TRUE'], ['10' => 'boolean'], $con));
    Assert::same([], $changes['legacyKept']);
    Assert::same([0, 0, 0], array_map(intval(...), $switches()), 'revoked switches stay off, and a removed one is written off');
    Propel::disableInstancePooling();

    // A suggestion covers what the person has with the least extra, and never raises anyone to administrator.
    $suggest = static fn (array $switches): array => (new UserRoleService())->suggestion([], $switches);
    Assert::same(['office-staff'], $suggest(['people.edit'])['roles']);
    Assert::same(['pastor'], $suggest(['notes', 'groups.manage'])['roles']);
    Assert::contains('Add people', $suggest(['notes'])['gains']);
    Assert::same(['ministries.manage-mine'], $suggest(['ministries.manage-all'])['roles']);
    Assert::same(['Manage Ministries'], $suggest(['ministries.manage-all'])['losses']);
    Assert::same(['Change ministry settings'], $suggest(['ministries.manage-mine'])['gains']);
    Assert::same(['roles' => [], 'gains' => [], 'losses' => ['Delete people', 'Delete families']], $suggest(['people.delete']));
    Assert::same(['administrator', 'pastor', 'finance-manager'], $suggest(['legacy-administrator'])['roles']);
    Assert::same([], $suggest(['legacy-administrator'])['gains']);
    Assert::count(1, $suggest(['legacy-administrator'])['losses'], 'only private notes');

    // Moving to roles takes nothing away but what the page listed, for the actor's own login too, and turns the switches off.
    $db->exec('UPDATE user_usr SET usr_Notes = 1, usr_Finance = 1, usr_ManageMyMinistries = 1 WHERE usr_per_ID = 2');
    $db->exec("UPDATE userconfig_ucfg SET ucfg_permission = 'TRUE' WHERE ucfg_per_id = 2 AND ucfg_name = 'bAddEvent'");
    $db->exec('UPDATE user_usr SET usr_Admin = 1 WHERE usr_per_ID = 3');
    Assert::false($user(2)->canExportPeople());
    Assert::true($user(2)->canExportPeopleLists(), 'a login not yet moved to roles keeps CSV and print on lists');
    $answers = static fn (int $id): array => array_map(static fn (string $permission): bool => (new AuthorizationService())->can($user($id), $permission), PermissionRegistry::keys());
    foreach ([2 => ['pastor', 'finance-manager', 'ministries.manage-mine'], 3 => ['administrator', 'pastor', 'finance-manager']] as $id => $confirmed) {
        Assert::contains($id, $users->getLegacySwitchUserIds());
        $before = $answers($id);
        Assert::exception(static fn () => $users->moveToRoles($user(3), $user($id), ['pastor']), RuntimeException::class, 'Their access has changed since you opened this page. Check it again.');
        $users->moveToRoles($user(3), $user($id), $confirmed);
        $lost = array_diff(array_keys(array_filter($before)), array_keys(array_filter($answers($id))));
        Assert::same($id === 3 ? ['notes.private.read'] : [], array_values(array_map(static fn (int $i): string => PermissionRegistry::keys()[$i], $lost)));
        Assert::same([], (new AuthorizationService())->legacySwitchRoleKeys($user($id)));
        Assert::true($user($id)->canExportPeopleLists(), 'Pastor and Church Administrator include export');
        Assert::false((new AuthorizationService())->reliesOnLegacyPermissions($user($id)));
        Assert::false(in_array($id, $users->getLegacySwitchUserIds(), true));
    }
    Assert::exception(static fn () => $users->moveToRoles($user(2), $user(3), []), RuntimeException::class, 'User must be an Admin');
    // Under Roles Only a switch grants nothing, so swapping your own would be a gain.
    $db->exec('UPDATE user_usr SET usr_Finance = 1 WHERE usr_per_ID = 3');
    $db->exec("DELETE uro FROM user_role_uro uro JOIN role_rol ON rol_ID = uro_rol_ID WHERE uro_usr_ID = 3 AND rol_Key = 'finance-manager'");
    SystemConfig::setValue('sAuthorizationMode', 'roles-only');
    Assert::exception(static fn () => $users->moveToRoles($user(3), $user(3), ['finance-manager']), RuntimeException::class, '%a%You cannot change your own roles.');
    SystemConfig::setValue('sAuthorizationMode', 'both');
    $db->exec('UPDATE user_usr SET usr_Finance = 0 WHERE usr_per_ID = 3');
    $db->exec('DELETE FROM user_role_uro WHERE uro_usr_ID IN (2, 3)');

    $keys = static fn (array $roles): array => array_column(array_merge(...array_column($service->preview(null, $roles, []), 'rows')), 'key');
    // Export and the email log are open to any administrator.
    Assert::contains('export.people', $keys(['administrator']));
    Assert::contains('communication.log.read', $keys(['administrator']));
    Assert::false(in_array('export.people', $keys(['notes']), true));
    Assert::false(in_array('communication.log.read', $keys(['email']), true));
    Assert::contains('communication.log.read', $keys(['email.log']));
    Assert::contains('email.settings.manage', $keys(['administrator']));
    Assert::contains('email.settings.manage', $keys(['legacy-administrator']));
    Assert::contains('email.settings.manage', $keys(['email.settings']));
    Assert::false(in_array('email.settings.manage', $keys(['email']), true));
    Assert::false(in_array('email.settings.manage', $keys(['office-staff']), true));
    foreach ([['administrator'], ['administrator', 'notes']] as $roles) {
        Assert::false(in_array('notes.private.read', $keys($roles), true), 'administrators do not read private notes');
        Assert::false(in_array('finance.reports.read', $keys($roles), true), 'administrators do not see giving');
    }
    foreach (['office-staff', 'pastor', 'people.export'] as $role) {
        Assert::contains('export.people', $keys([$role]), $role);
    }
    Assert::contains('notes.private.read', $keys(['legacy-administrator']));
    // #13818: the Group Member Roles Editor is its own access area, given to the office, the pastor and administrators.
    foreach (['office-staff', 'pastor', 'administrator', 'legacy-administrator', 'groups.roles'] as $role) {
        Assert::contains('groups.roles.manage', $keys([$role]), $role);
    }
    Assert::false(in_array('groups.roles.manage', $keys(['groups.manage']), true), 'Groups: Manage keeps exactly what it had');
    foreach (['office-staff', 'pastor', 'administrator', 'legacy-administrator', 'groups.settings'] as $role) {
        Assert::contains('groups.settings.manage', $keys([$role]), $role);
    }
    Assert::false(in_array('groups.settings.manage', $keys(['groups.manage']), true), 'Groups: Manage does not change Groups settings');
    Assert::false(in_array('notes.private.read', $keys(['notes']), true));

    // A role the church defines: what it grants follows its areas, whatever the editor holds.
    $db->exec("INSERT INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedAt) SELECT 3, rol_ID, NOW() FROM role_rol WHERE rol_Key = 'administrator'");
    $editor = new RoleEditorService();
    $key = $editor->save($user(1), null, ' Office ', ['groups.manage', 'places-manager', 'people.edit', 'administrator']);
    $roleId = CustomRoles::all()[$key]['id'];
    $db->exec("DELETE FROM role_grant_rgr WHERE rgr_rol_ID = $roleId AND rgr_Permission IN ('people.register.read', 'people.register.update')");
    CustomRoles::forget();
    Assert::same(['people.edit', 'groups.manage', 'places-manager'], (new UserRoleService())->areasOf($key), 'a stored People: Edit area remains selected and still excludes administrator access');
    (new UserRoleService())->saveRoles($user(1), $user(2), [$key], null, $con);
    $can = static fn (string $permission): bool => (new AuthorizationService())->can($user(2), $permission, false);
    Assert::true($can('groups.manage'));
    Assert::true($can('people.register.read'));
    Assert::true($can('people.register.update'));
    Assert::false($can('people.create'));
    Assert::false($user(2)->canExportPeopleLists(), 'once on roles, only export.people opens it');
    $refused = static fn (callable $change, string $message) => Assert::exception($change, RuntimeException::class, $message);
    $refused(static fn () => $editor->save($user(1), null, 'office', ['notes']), 'Another role already has this name.');
    $refused(static fn () => $editor->save($user(1), null, 'owner', ['notes']), 'Another role already has this name.');
    $refused(static fn () => $editor->save($user(1), null, 'Empty', []), 'Choose at least one thing this role can do.');
    $refused(static fn () => $editor->save($user(2), null, 'Mine', ['places-manager']), 'User must be an Admin');
    $refused(static fn () => $editor->delete($user(1), $key), '1 login holds this role. Take the role away before you delete it.');
    Assert::true($can('groups.manage'), 'a refused change leaves the role as it was');

    $editor->save($user(3), $key, 'Office', ['places-manager', 'finance']);
    Assert::false($can('groups.manage'), 'an edit changes what a holder can do');
    Assert::false($can('people.register.read'));
    Assert::false($can('people.register.update'));
    Assert::true($can('finance.reports.read'), 'an administrator adds access they do not hold');
    Assert::true($can('places.manage'));
    (new UserRoleService())->saveRoles($user(1), $user(3), ['administrator', $key], null, $con);
    $refused(static fn () => $editor->save($user(3), $key, 'Office 2', ['places-manager']), 'You cannot change a role you hold.');
    (new UserRoleService())->saveRoles($user(1), $user(2), [], null, $con);
    (new UserRoleService())->saveRoles($user(1), $user(3), [], null, $con);
    $editor->delete($user(1), $key);
    $refused(static fn () => $editor->delete($user(1), $key), 'Role not found');
    Assert::same(
        ['role.created', 'role.updated', 'role.deleted'],
        $db->query('SELECT rau_Action FROM role_audit_rau WHERE rau_Subject_usr_ID IS NULL ORDER BY rau_ID')->fetchAll(PDO::FETCH_COLUMN),
    );

    // A disabled role is kept but gives nothing, cannot be given, and leaves the old permission of the same name alone.
    $roles = static fn (int $id, array $keys): array => (new UserRoleService())->saveRoles($user(1), $user($id), $keys, null, $con);
    $db->exec('UPDATE user_usr SET usr_Notes = 0, usr_Finance = 0, usr_ManageMyMinistries = 0, usr_AddRecords = 0 WHERE usr_per_ID IN (2, 3)');
    $roles(2, ['pastor', 'office-staff']);
    $editor->setDisabled($user(1), 'pastor', true);
    Assert::false($can('notes.read'));
    Assert::true($can('people.create'), 'another role still gives its access');
    Assert::contains('pastor', (new AuthorizationService())->assignedRoleKeys($user(2)));
    Assert::same('pastor', array_key_last((new UserRoleService())->offered()));
    Assert::same(['office-staff'], (new UserRoleService())->suggestion([], ['notes', 'people.edit'])['roles']);
    $refused(static fn () => $con->transaction(fn () => $roles(3, ['pastor'])), 'Pastor: This role is disabled.');
    $refused(static fn () => $editor->setDisabled($user(2), 'pastor', false), 'User must be an Admin');
    $refused(static fn () => $editor->setDisabled($user(1), 'owner', true), 'Role not found');
    $roles(3, ['administrator', 'office-staff']);
    $db->exec("INSERT INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedAt) SELECT 3, rol_ID, NOW() FROM role_rol WHERE rol_Key = 'pastor'");
    $refused(static fn () => $editor->setDisabled($user(3), 'pastor', false), 'You cannot change a role you hold.');
    $roles(3, []);
    $editor->setDisabled($user(1), 'pastor', false);
    Assert::true($can('notes.read'), 'enabling gives it back');
    $roles(2, []);

    $db->exec('UPDATE user_usr SET usr_ManageMyMinistries = 1 WHERE usr_per_ID = 2');
    $editor->setDisabled($user(1), 'ministries.manage-mine', true);
    Assert::true((new AuthorizationService())->reliesOnLegacyPermissions($user(2)));
    Assert::contains('ministries.access', $keys(['ministries.manage-mine']), 'the piece of a custom role still works');
    $editor->setDisabled($user(1), 'ministries.manage-mine', false);
    $db->exec('UPDATE user_usr SET usr_ManageMyMinistries = 0 WHERE usr_per_ID = 2');

    // Church Administrator can be disabled only while someone else can still manage the site.
    $adminSwitches = $db->query('SELECT usr_per_ID, usr_Admin FROM user_usr')->fetchAll(PDO::FETCH_KEY_PAIR);
    $db->exec("UPDATE user_role_uro JOIN role_rol ON rol_ID = uro_rol_ID SET uro_rol_ID = (SELECT rol_ID FROM (SELECT rol_ID FROM role_rol WHERE rol_Key = 'administrator') AS a) WHERE uro_usr_ID = 1 AND rol_Key = 'legacy-administrator'");
    $db->exec('UPDATE user_usr SET usr_Admin = 0');
    $refused(static fn () => $editor->setDisabled($user(1), 'administrator', true), 'You cannot change a role you hold.');
    $db->exec("INSERT INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedAt) SELECT 3, rol_ID, NOW() FROM role_rol WHERE rol_Key = 'legacy-administrator'");
    $db->exec("UPDATE person_per SET per_DateDeactivated = '2020-01-01' WHERE per_ID = 3");
    $refused(static fn () => $editor->setDisabled($user(3), 'administrator', true), 'Nobody would be left to manage ChurchCRM. Choose an Owner first.');
    Assert::same('0', (string) $db->query("SELECT rol_Disabled FROM role_rol WHERE rol_Key = 'administrator'")->fetchColumn());
    $db->exec('UPDATE user_usr SET usr_IsOwner = 1 WHERE usr_per_ID = 1');
    $editor->setDisabled($user(1), 'administrator', true);
    Assert::true((new AuthorizationService())->can($user(1), 'system.admin'), 'the Owner needs no role');
    $editor->setDisabled($user(1), 'administrator', false);
    $db->exec('UPDATE user_usr SET usr_IsOwner = 0 WHERE usr_per_ID = 1');
    $db->exec('UPDATE person_per SET per_DateDeactivated = NULL WHERE per_ID = 3');
    $db->exec('DELETE FROM user_role_uro WHERE uro_usr_ID = 3');
    foreach ($adminSwitches as $id => $switch) {
        $db->exec("UPDATE user_usr SET usr_Admin = $switch WHERE usr_per_ID = $id");
    }

    // The target's admin switch is removed on another connection after the target was loaded: its
    // administrator role is now all it has, and nobody else who can sign in is an administrator.
    $db->exec("UPDATE person_per SET per_DateDeactivated = '2020-01-01' WHERE per_ID = 1");
    $db->exec('UPDATE user_usr SET usr_Admin = 0 WHERE usr_per_ID <> 3');
    $db->exec('UPDATE user_usr SET usr_Admin = 1 WHERE usr_per_ID = 3');
    $db->exec("INSERT INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedAt) SELECT 3, rol_ID, NOW() FROM role_rol WHERE rol_Key = 'administrator'");
    $target = $user(3);
    Assert::true((bool) $target->getAdmin());
    $db->exec('UPDATE user_usr SET usr_Admin = 0 WHERE usr_per_ID = 3');
    Assert::exception(
        static fn () => $con->transaction(fn (): array => (new UserRoleService())->saveRoles($user(1), $target, [], ['legacy-administrator'], $con)),
        RuntimeException::class,
        "Can't remove administrator access from the only administrator who can sign in",
    );

    // Inside a caller's transaction the welcome email waits for the caller.
    SystemConfig::setValue('bEnabledEmail', '1');
    SystemConfig::setValue('sSMTPHost', '127.0.0.1:1');
    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_Email, per_DateEntered) VALUES (4, 'Nia', 'New', 'nia@example.com', NOW())");
    $attempts = static fn (): int => array_sum(array_map(
        static fn (string $log): int => substr_count((string) file_get_contents($log), 'New account email failed'),
        glob(APP_ROOT . '/logs/*.log'),
    ));
    $attemptsBefore = $attempts();
    $send = null;
    $users = new UserService();
    $con->beginTransaction();
    $users->createUser(4, 'nia.new', true, static function (Closure $deferred) use (&$send): void {
        $send = $deferred;
    });
    $con->rollBack();
    Assert::same($attemptsBefore, $attempts(), 'nothing is sent for a rolled-back account');
    Assert::type(Closure::class, $send);
    $send();
    Assert::same($attemptsBefore + 1, $attempts(), 'the caller sends it');

    // A send that throws is logged, not thrown: the account is already committed by then.
    $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_Email, per_DateEntered) VALUES (5, 'Gil', 'Gone', 'gil@example.com', NOW())");
    $con->beginTransaction();
    $users->createUser(5, 'gil.gone', true, static function (Closure $deferred) use (&$send): void {
        $send = $deferred;
    });
    $con->rollBack();
    $db->exec('DELETE FROM person_per WHERE per_ID = 5');
    PersonTableMap::clearInstancePool();
    Assert::noError($send);

    // An actor no longer an administrator when the lock is taken creates no account.
    $db->exec('UPDATE user_usr SET usr_Admin = 0 WHERE usr_per_ID = 3');
    $db->exec('DELETE FROM user_role_uro WHERE uro_usr_ID = 3');
    Assert::exception(
        static fn () => $con->transaction(fn () => $users->createFromEditor(new UserRoleService(), $user(3), 4, 'nia.new', [], static fn (): null => null, $con)),
        RuntimeException::class,
        'User must be an Admin',
    );
    Assert::same(0, (int) $db->query('SELECT COUNT(*) FROM user_usr WHERE usr_per_ID = 4')->fetchColumn());
} finally {
    Propel::getServiceContainer()->closeConnections();
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
