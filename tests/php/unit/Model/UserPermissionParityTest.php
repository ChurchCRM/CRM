<?php

declare(strict_types=1);

/**
 * Compares RBAC predicates with the recorded V1 answers.
 */

use ChurchCRM\Authorization\AuthorizationService;
use ChurchCRM\Authorization\PermissionRegistry;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\Map\RoleTableMap;
use ChurchCRM\model\ChurchCRM\Map\UserRoleTableMap;
use ChurchCRM\model\ChurchCRM\Map\VolunteerScopeTableMap;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\model\ChurchCRM\UserConfig;
use ChurchCRM\Portal\Auth\PortalMemberUser;
use Propel\Runtime\Adapter\Pdo\SqliteAdapter;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

// usr_EditSelf and isEditSelf*() are gone. These are the switches that exist, apart from Admin.
const SWITCHES = [
    'AddRecords',
    'EditRecords',
    'DeleteRecords',
    'ManageGroups',
    'Finance',
    'ManageFundraisers',
    'ManageMinistries',
    'ManageMyMinistries',
    'Notes',
    'AddEvent',
    'Email',
];

// Includes bManageMinistries and bManageMyMinistries, which isEnabledSecurity() does not read from the columns.
const SECURITY_NAMES = [
    'bAll',
    'bAdmin',
    'bAddRecords',
    'bEditRecords',
    'bDeleteRecords',
    'bManageGroups',
    'bFinance',
    'bNotes',
    'bAddEvent',
    'bEmailMailto',
    'bManageMinistries',
    'bManageMyMinistries',
];

const OTHER_PERSON_ID = 1;

$snapshotPath = __DIR__ . '/fixtures/v1-permission-answers.json';
$actual = recordFixtures();

Assert::true(is_file($snapshotPath), 'Committed snapshot is missing: ' . $snapshotPath);
$expected = json_decode((string) file_get_contents($snapshotPath), true, 512, JSON_THROW_ON_ERROR);
$rbacDenials = [
    'portal' => [
        'canReadFamily', 'canReadPerson', 'canViewEvents', 'canManageEvents', 'canWriteEvents',
    ],
    'module-off-events' => [
        'isAddEventEnabled', 'isAddEvent', 'canViewEvents', 'canManageEvents', 'canWriteEvents',
    ],
];
$rbacSecurityDenials = [
    'portal' => ['bAll', 'bAddEvent', 'bEmailMailto'],
    'module-off-events' => ['bAddEvent'],
    'module-off-finance' => ['bFinance'],
];
Assert::same(array_column($expected, 'name'), array_column($actual, 'name'), 'fixture names');
foreach ($actual as $index => $fixture) {
    $name = $fixture['name'];
    $baseline = $expected[$index];
    foreach ($rbacDenials[$name] ?? [] as $predicate) {
        Assert::true($baseline['answers'][$predicate], $name . ' V1 ' . $predicate);
        $baseline['answers'][$predicate] = false;
    }
    foreach ($rbacSecurityDenials[$name] ?? [] as $setting) {
        Assert::true($baseline['answers']['isEnabledSecurity'][$setting], $name . ' V1 ' . $setting);
        $baseline['answers']['isEnabledSecurity'][$setting] = false;
    }
    Assert::same(normalize($baseline), normalize($fixture), $name);
}

applyModules(['bEnabledFinance' => true, 'bEnabledEvents' => true, 'bEnabledFundraiser' => true]);
$connection = Propel::getConnection('default');
$connection->exec("CREATE TABLE version_ver (ver_ID INTEGER, ver_version TEXT)");
$connection->exec("INSERT INTO version_ver VALUES (1, '7.8.8')");
$connection->exec("CREATE TABLE role_rol (rol_ID INTEGER, rol_Key TEXT, rol_Kind TEXT)");
$connection->exec("INSERT INTO role_rol VALUES (1, 'administrator', 'builtin'), (2, 'people.edit', 'builtin'), (3, 'places-manager', 'builtin'), (4, 'legacy-administrator', 'builtin')");
$connection->exec("CREATE TABLE user_role_uro (uro_usr_ID INTEGER, uro_rol_ID INTEGER)");
$connection->exec("INSERT INTO user_role_uro VALUES (100, 1), (101, 2), (104, 3), (110, 4)");

$coreAdmin = (new User())->setPersonId(100)->setIsOwner(false)->setAdmin(true)->setFinance(true);
$coreAdmin->setNew(false);
$editor = (new User())->setPersonId(101)->setIsOwner(false)->setFinance(true);
$editor->setNew(false);
$placesManager = (new User())->setPersonId(104)->setIsOwner(false)->setAddRecords(true);
$placesManager->setNew(false);
$legacyEditor = (new User())->setPersonId(111)->setIsOwner(false)->setEditRecords(true);
$legacy = (new User())->setPersonId(105)->setAdmin(true);
$legacySwitches = (new User())->setPersonId(106)
    ->setAddRecords(true)->setEditRecords(true)->setDeleteRecords(true)->setManageGroups(true)
    ->setFinance(true)->setManageFundraisers(true)->setManageMinistries(true)->setManageMyMinistries(true)->setNotes(true);
$legacySwitches->addUserConfig(permissionRow('bAddEvent', true));
$legacySwitches->addUserConfig(permissionRow('bEmailMailto', true));
$legacySwitches->addUserConfig(permissionRow('bPluginExample', true));
$owner = (new User())->setPersonId(102)->setIsOwner(true);
$authorization = new AuthorizationService();

// The default mode honors each V1 grant alongside the assigned role grants.
Assert::true($coreAdmin->isAdmin());
Assert::true($coreAdmin->isFinanceEnabled());
Assert::true($coreAdmin->isEditRecordsEnabled());
Assert::true($editor->isEditRecordsEnabled());
Assert::true($editor->isFinanceEnabled());
Assert::false($editor->isAdmin());
Assert::true($placesManager->isManagePlacesEnabled());
Assert::true($placesManager->isAddRecordsEnabled());
Assert::true($legacyEditor->canRecordRegisterEntries());
Assert::true($legacyEditor->canReadChurchRegister());
Assert::false($placesManager->canRecordRegisterEntries());
Assert::false($placesManager->canReadChurchRegister());
Assert::true($legacySwitches->isEnabledSecurity('bPluginExample'));
foreach (PermissionRegistry::keys() as $permission) {
    Assert::true($authorization->can($legacy, $permission), $permission);
}
Assert::false($authorization->can($legacy, 'system.admin', false));
foreach ([$legacy, $legacySwitches, $coreAdmin, $editor, $placesManager] as $switchHolder) {
    Assert::true($authorization->reliesOnLegacyPermissions($switchHolder));
}
Assert::false($authorization->reliesOnLegacyPermissions($owner));
Assert::false($authorization->reliesOnLegacyPermissions((new User())->setPersonId(107)->setIsOwner(false)));

// A login with only a plugin userconfig grant blocks Roles Only until disabled or covered by a role.
$pluginOnly = (new User())->setPersonId(108)->setIsOwner(false);
$pluginOnly->addUserConfig(permissionRow('bPluginExample', true));
Assert::true($authorization->reliesOnLegacyPermissions($pluginOnly));

$pluginDisabled = (new User())->setPersonId(109)->setIsOwner(false);
$pluginDisabled->addUserConfig(permissionRow('bPluginExample', false));
Assert::false($authorization->reliesOnLegacyPermissions($pluginDisabled));

$pluginCoveredByRole = (new User())->setPersonId(110)->setIsOwner(false);
$pluginCoveredByRole->setNew(false);
$pluginCoveredByRole->addUserConfig(permissionRow('bPluginExample', true));
Assert::false($authorization->reliesOnLegacyPermissions($pluginCoveredByRole));

// List export stays with logins still on their switches, and leaves a login with no role and no switch.
$roleless = (new User())->setPersonId(111)->setIsOwner(false);
$roleless->setNew(false);
$roleless->initUserConfigs();
$financeSwitchOnly = (new User())->setPersonId(112)->setIsOwner(false)->setFinance(true);
$financeSwitchOnly->setNew(false);
$financeSwitchOnly->initUserConfigs();
foreach ([$legacySwitches, $editor, $placesManager, $pluginOnly, $financeSwitchOnly] as $switchHolder) {
    Assert::true($authorization->canExportPeopleLists($switchHolder));
    Assert::true($authorization->exportsPeopleListsOnlyBySwitches($switchHolder));
}
Assert::false($authorization->canExportPeopleLists($roleless));
$editRoleOnly = (new User())->setPersonId(101)->setIsOwner(false);
$editRoleOnly->setNew(false);
$editRoleOnly->initUserConfigs();
Assert::false($authorization->canExportPeopleLists($editRoleOnly));
Assert::true($authorization->canExportPeopleLists($legacy));
Assert::false($authorization->exportsPeopleListsOnlyBySwitches($coreAdmin));
Assert::true($authorization->canExportPeopleLists($owner));
Assert::false($authorization->exportsPeopleListsOnlyBySwitches($owner));
// Roles Only would take list export from a roleless login whose only switch is for a module that is off.
applyModules(['bEnabledFinance' => false, 'bEnabledEvents' => true, 'bEnabledFundraiser' => true]);
Assert::false($authorization->reliesOnLegacyPermissions($financeSwitchOnly));
Assert::true($authorization->exportsPeopleListsOnlyBySwitches($financeSwitchOnly));
// User Details labels that login the same way the Users list and the Roles Only preflight do.
Assert::true($authorization->showsLegacyPermissions($financeSwitchOnly));
Assert::false($authorization->showsLegacyPermissions($roleless));
applyModules(['bEnabledFinance' => true, 'bEnabledEvents' => true, 'bEnabledFundraiser' => true]);
Assert::true($authorization->showsLegacyPermissions($financeSwitchOnly));
applyModules(['sAuthorizationMode' => 'roles-only', 'bEnabledFinance' => false]);
Assert::false($authorization->showsLegacyPermissions($financeSwitchOnly));
applyModules(['bEnabledFinance' => true, 'bEnabledEvents' => true, 'bEnabledFundraiser' => true]);

applyModules(['sAuthorizationMode' => 'roles-only', 'bEnabledFinance' => true, 'bEnabledEvents' => true, 'bEnabledFundraiser' => true]);
Assert::false($authorization->canExportPeopleLists($legacySwitches));
Assert::false($authorization->exportsPeopleListsOnlyBySwitches($legacySwitches));
Assert::true($coreAdmin->isAdmin());
Assert::false($coreAdmin->isFinanceEnabled());
Assert::false($coreAdmin->canReadNotes());
Assert::false($coreAdmin->canReadPrivateNotes());
Assert::false($coreAdmin->isEnabledSecurity('bFinance'));
Assert::true($coreAdmin->isEditRecordsEnabled());
Assert::true($coreAdmin->isDeleteRecordsEnabled());
Assert::true($editor->isEditRecordsEnabled());
Assert::false($editor->isFinanceEnabled());
Assert::true($editor->canRecordRegisterEntries());
Assert::true($editor->canReadChurchRegister());
Assert::true($coreAdmin->canReadChurchRegister());
Assert::false($legacyEditor->canRecordRegisterEntries());
Assert::false($legacyEditor->canReadChurchRegister());
Assert::true($placesManager->isManagePlacesEnabled());
Assert::false($placesManager->isAddRecordsEnabled());
Assert::false($legacySwitches->isEnabledSecurity('bPluginExample'));
foreach (PermissionRegistry::keys() as $permission) {
    $staffDefault = in_array($permission, ['directory.read', 'events.read'], true);
    Assert::same($staffDefault, $authorization->can($legacy, $permission), $permission);
    Assert::same($staffDefault, $authorization->can($legacySwitches, $permission), $permission);
    Assert::true($authorization->can($owner, $permission), $permission);
    Assert::false($authorization->can(PortalMemberUser::forPerson(103)->setIsOwner(true), $permission), $permission);
}
Assert::true($owner->isEnabledSecurity('bPluginExample'));
Assert::false(PortalMemberUser::forPerson(103)->setIsOwner(true)->isEnabledSecurity('bPluginExample'));
applyModules(['sAuthorizationMode' => 'roles-only', 'bEnabledFinance' => false]);
Assert::false($owner->isFinanceEnabled());
Assert::false($owner->isEnabledSecurity('bFinance'));

applyModules(['sAuthorizationMode' => 'both', 'bEnabledFinance' => true]);
Assert::true($coreAdmin->isFinanceEnabled());
Assert::true($editor->isFinanceEnabled());
Assert::true($legacy->isAdmin());

/**
 * @param array<mixed> $value
 * @return array<mixed>
 */
function normalize(array $value): array
{
    foreach ($value as $key => $item) {
        if (is_array($item)) {
            $value[$key] = normalize($item);
        }
    }
    ksort($value);

    return $value;
}

/**
 * @return list<array<string, mixed>>
 */
function recordFixtures(): array
{
    prepareScopeStore();

    $on = static fn (bool $finance = true, bool $fundraiser = true, bool $events = true): array => [
        'bEnabledFinance' => $finance,
        'bEnabledFundraiser' => $fundraiser,
        'bEnabledEvents' => $events,
        'bPortalShowVolunteer' => false,
    ];

    $specs = [
        spec('zero', false, [], $on()),
        spec('admin', true, [], $on()),
    ];
    foreach (SWITCHES as $switch) {
        $specs[] = spec('switch-' . $switch, false, [$switch], $on());
    }
    $count = count(SWITCHES);
    for ($i = 0; $i < $count; $i++) {
        for ($j = $i + 1; $j < $count; $j++) {
            $specs[] = spec('pair-' . SWITCHES[$i] . '+' . SWITCHES[$j], false, [SWITCHES[$i], SWITCHES[$j]], $on());
        }
    }
    $specs[] = spec('portal', false, SWITCHES, $on(), 'portal');
    $specs[] = spec('coordinator-with-ministry-scope', false, ['ManageMyMinistries'], $on(), 'staff', [
        ['type' => 'ministry', 'id' => 42],
    ]);
    $specs[] = spec('coordinator-without-scope', false, ['ManageMyMinistries'], $on());
    $specs[] = spec('module-off-finance', true, [], $on(finance: false));
    $specs[] = spec('module-off-fundraiser', true, [], $on(fundraiser: false));
    $specs[] = spec('module-off-events', true, [], $on(events: false));

    $recorded = [];
    foreach ($specs as $index => $spec) {
        $recorded[] = record($spec, 1000 + $index);
    }

    return $recorded;
}

/**
 * @param list<string> $switches
 * @param array<string, bool|string> $modules
 * @param list<array{type: string, id: int}> $scopes
 * @return array<string, mixed>
 */
function spec(
    string $name,
    bool $admin,
    array $switches,
    array $modules,
    string $principal = 'staff',
    array $scopes = [],
): array {
    return [
        'name' => $name,
        'principal' => $principal,
        'admin' => $admin,
        'switches' => $switches,
        'modules' => $modules,
        'scopes' => $scopes,
    ];
}

/**
 * @param array<string, mixed> $spec
 * @return array<string, mixed>
 */
function record(array $spec, int $personId): array
{
    applyModules($spec['modules']);
    replaceScopes($personId, $spec['scopes']);

    $user = $spec['principal'] === 'portal'
        ? PortalMemberUser::forPerson($personId)
        : (new User())->setPersonId($personId);

    $user->setAdmin($spec['admin']);
    $on = array_flip($spec['switches']);
    $user->setAddRecords(isset($on['AddRecords']));
    $user->setEditRecords(isset($on['EditRecords']));
    $user->setDeleteRecords(isset($on['DeleteRecords']));
    $user->setManageGroups(isset($on['ManageGroups']));
    $user->setFinance(isset($on['Finance']));
    $user->setManageFundraisers(isset($on['ManageFundraisers']));
    $user->setManageMinistries(isset($on['ManageMinistries']));
    $user->setManageMyMinistries(isset($on['ManageMyMinistries']));
    $user->setNotes(isset($on['Notes']));
    $user->addUserConfig(permissionRow('bAddEvent', isset($on['AddEvent'])));
    $user->addUserConfig(permissionRow('bEmailMailto', isset($on['Email'])));

    $security = [];
    foreach (SECURITY_NAMES as $name) {
        $security[$name] = $user->isEnabledSecurity($name);
    }

    $spec['personId'] = $personId;
    $spec['answers'] = [
        'isAdmin' => $user->isAdmin(),
        'isAddRecordsEnabled' => $user->isAddRecordsEnabled(),
        'isEditRecordsEnabled' => $user->isEditRecordsEnabled(),
        'isDeleteRecordsEnabled' => $user->isDeleteRecordsEnabled(),
        'isManageGroupsEnabled' => $user->isManageGroupsEnabled(),
        'isFinanceEnabled' => $user->isFinanceEnabled(),
        'isManageFundraisersEnabled' => $user->isManageFundraisersEnabled(),
        'isManageMinistriesEnabled' => $user->isManageMinistriesEnabled(),
        'isManageMyMinistriesEnabled' => $user->isManageMyMinistriesEnabled(),
        'isNotesEnabled' => $user->isNotesEnabled(),
        'canReadNotes' => $user->canReadNotes(),
        'isAddEventEnabled' => $user->isAddEventEnabled(),
        'isAddEvent' => $user->isAddEvent(),
        'isEmailEnabled' => $user->isEmailEnabled(),
        'canViewEvents' => $user->canViewEvents(),
        'canManageEvents' => $user->canManageEvents(),
        'canWriteEvents' => $user->canWriteEvents(),
        'isEventsEnabled' => User::isEventsEnabled(),
        'isVolunteerCoordinatorEnabled' => $user->isVolunteerCoordinatorEnabled(),
        'isVolunteerTeamLeaderEnabled' => $user->isVolunteerTeamLeaderEnabled(),
        'canReadFamily' => $user->canReadFamily(OTHER_PERSON_ID),
        'canReadPerson' => $user->canReadPerson(OTHER_PERSON_ID),
        'canReadAttendanceSelf' => $user->canReadAttendance($personId),
        'canReadAttendanceOther' => $user->canReadAttendance(OTHER_PERSON_ID),
        'canReadPrivateNotes' => $user->canReadPrivateNotes(),
        'canWriteNoteOnFamily' => $user->canWriteNoteOnFamily(),
        'isEnabledSecurity' => $security,
    ];

    return $spec;
}

function permissionRow(string $name, bool $granted): UserConfig
{
    $row = new UserConfig();
    $row->setName($name);
    $row->setPermission($granted ? 'TRUE' : 'FALSE');

    return $row;
}

/**
 * @param array<string, bool|string> $modules
 */
function applyModules(array $modules): void
{
    $configs = [];
    foreach ($modules as $name => $value) {
        $stored = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
        $bool = is_bool($value) ? $value : false;
        $configs[$name] = new readonly class($stored, $bool) {
            public function __construct(private string $stored, private bool $bool)
            {
            }

            public function getValue(): string
            {
                return $this->stored;
            }

            public function getBooleanValue(): bool
            {
                return $this->bool;
            }
        };
    }

    (new ReflectionProperty(SystemConfig::class, 'configs'))->setValue(null, $configs);
}

function prepareScopeStore(): void
{
    $container = Propel::getServiceContainer();
    $container->setAdapterClass('default', SqliteAdapter::class);
    $manager = new ConnectionManagerSingle('default');
    $manager->setConfiguration([
        'dsn' => 'sqlite::memory:',
        'user' => '',
        'password' => '',
    ]);
    $container->setConnectionManager($manager);
    $container->setDefaultDatasource('default');
    $container->initDatabaseMaps([
        'default' => [RoleTableMap::class, UserRoleTableMap::class, VolunteerScopeTableMap::class],
    ]);

    Propel::getConnection('default')->exec(
        'CREATE TABLE volunteer_scope_vscp (
            vscp_ID INTEGER PRIMARY KEY AUTOINCREMENT,
            vscp_per_ID INTEGER NOT NULL,
            vscp_ScopeType TEXT NOT NULL,
            vscp_ScopeId INTEGER NOT NULL,
            vscp_GrantedDate TEXT NOT NULL,
            vscp_GrantedBy_per_ID INTEGER
        )',
    );
}

/**
 * @param list<array{type: string, id: int}> $scopes
 */
function replaceScopes(int $personId, array $scopes): void
{
    $connection = Propel::getConnection('default');
    $delete = $connection->prepare('DELETE FROM volunteer_scope_vscp WHERE vscp_per_ID = :person');
    $delete->execute([':person' => $personId]);

    $insert = $connection->prepare(
        'INSERT INTO volunteer_scope_vscp
            (vscp_per_ID, vscp_ScopeType, vscp_ScopeId, vscp_GrantedDate)
         VALUES (:person, :type, :scope, :granted)',
    );
    foreach ($scopes as $scope) {
        $insert->execute([
            ':person' => $personId,
            ':type' => $scope['type'],
            ':scope' => $scope['id'],
            ':granted' => '2026-01-01 00:00:00',
        ]);
    }
}
