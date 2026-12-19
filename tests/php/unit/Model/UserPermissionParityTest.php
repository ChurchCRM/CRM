<?php

declare(strict_types=1);

/**
 * Compares RBAC predicates with the recorded V1 answers.
 */

use ChurchCRM\Authorization\BuiltinRoles;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\Map\RoleTableMap;
use ChurchCRM\model\ChurchCRM\Map\UserRoleTableMap;
use ChurchCRM\model\ChurchCRM\Map\VolunteerScopeTableMap;
use ChurchCRM\model\ChurchCRM\User;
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

const SWITCH_ROLES = [
    'AddRecords' => 'people.add',
    'EditRecords' => 'people.edit',
    'DeleteRecords' => 'people.delete',
    'ManageGroups' => 'groups.manage',
    'Finance' => 'finance',
    'ManageFundraisers' => 'fundraisers.manage',
    'ManageMinistries' => 'ministries.manage-all',
    'ManageMyMinistries' => 'ministries.manage-mine',
    'Notes' => 'notes',
    'AddEvent' => 'events.add',
    'Email' => 'email',
];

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

applyModules(['bEnabledFinance' => true]);
$connection = Propel::getConnection('default');
$connection->exec('INSERT INTO user_role_uro VALUES (100, ' . roleId('administrator') . '), (101, ' . roleId('administrator') . '), (101, ' . roleId('people.edit') . ')');

$coreAdmin = (new User())->setPersonId(100)->setIsOwner(false);
$coreAdmin->setNew(false);
Assert::true($coreAdmin->isAdmin());
Assert::false($coreAdmin->isFinanceEnabled());
Assert::false($coreAdmin->isEnabledSecurity('bFinance'));
Assert::false($coreAdmin->isEditRecordsEnabled());

$editor = (new User())->setPersonId(101)->setIsOwner(false);
$editor->setNew(false);
Assert::true($editor->isAdmin());
Assert::true($editor->isEditRecordsEnabled());
Assert::true($editor->isEnabledSecurity('bEditRecords'));
Assert::false($editor->isAddRecordsEnabled());

$owner = (new User())->setPersonId(102)->setIsOwner(true);
Assert::true($owner->isAdmin());
Assert::true($owner->isFinanceEnabled());
Assert::true($owner->isEnabledSecurity('bPluginExample'));
Assert::false(PortalMemberUser::forPerson(103)->setIsOwner(true)->isEnabledSecurity('bPluginExample'));
applyModules(['bEnabledFinance' => false]);
Assert::false($owner->isFinanceEnabled());
Assert::false($owner->isEnabledSecurity('bFinance'));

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

    if ($spec['principal'] !== 'portal') {
        $connection = Propel::getConnection('default');
        $connection->prepare('DELETE FROM user_role_uro WHERE uro_usr_ID = ?')->execute([$personId]);
        $insert = $connection->prepare('INSERT INTO user_role_uro (uro_usr_ID, uro_rol_ID) VALUES (?, ?)');
        if ($spec['admin']) {
            $insert->execute([$personId, roleId(BuiltinRoles::LEGACY_ADMINISTRATOR)]);
        }
        foreach ($spec['switches'] as $switch) {
            $insert->execute([$personId, roleId(SWITCH_ROLES[$switch])]);
        }
        // IsOwner is lazy. Setting it keeps getIsOwner() off the database.
        $user->setIsOwner(false);
        $user->setNew(false);
    }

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

function roleId(string $key): int
{
    static $ids = null;
    if ($ids === null) {
        $ids = [];
        $n = 1;
        foreach (array_keys(BuiltinRoles::all()) as $role) {
            $ids[$role] = $n++;
        }
    }

    return $ids[$key];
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
        $configs[$name] = new class($stored, $bool) {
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

    $connection = Propel::getConnection('default');
    $connection->exec('CREATE TABLE version_ver (ver_ID INTEGER, ver_version TEXT)');
    $connection->exec("INSERT INTO version_ver VALUES (1, '7.9.1')");
    $connection->exec('CREATE TABLE role_rol (rol_ID INTEGER, rol_Key TEXT, rol_Kind TEXT)');
    $connection->exec('CREATE TABLE user_role_uro (uro_usr_ID INTEGER, uro_rol_ID INTEGER)');
    $connection->exec(
        'CREATE TABLE userconfig_ucfg (
            ucfg_per_id INTEGER,
            ucfg_id INTEGER,
            ucfg_name TEXT,
            ucfg_value TEXT,
            ucfg_type TEXT,
            ucfg_tooltip TEXT,
            ucfg_permission TEXT,
            ucfg_cat TEXT
        )',
    );
    $insertRole = $connection->prepare('INSERT INTO role_rol (rol_ID, rol_Key, rol_Kind) VALUES (?, ?, \'builtin\')');
    foreach (array_keys(BuiltinRoles::all()) as $role) {
        $insertRole->execute([roleId($role), $role]);
    }

    $connection->exec(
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
