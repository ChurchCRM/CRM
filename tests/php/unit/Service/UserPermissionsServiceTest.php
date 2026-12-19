<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\model\ChurchCRM\Map\RoleTableMap;
use ChurchCRM\model\ChurchCRM\Map\UserRoleTableMap;
use ChurchCRM\model\ChurchCRM\User;
use ChurchCRM\Service\UserPermissionsService;
use ChurchCRM\Portal\Auth\PortalMemberUser;
use Propel\Runtime\Adapter\Pdo\SqliteAdapter;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$setting = static fn (string $value) => new class($value) {
    public function __construct(private string $value) {}
    public function getValue(): string { return $this->value; }
    public function getBooleanValue(): bool { return $this->value === '1'; }
};
(new \ReflectionProperty(SystemConfig::class, 'configs'))->setValue(null, [
    'bEnabledFinance' => $setting('0'),
    'bEnabledFundraiser' => $setting('1'),
    'bEnabledEvents' => $setting('0'),
]);

// Neither principal leads a team; seeding the memo keeps the scope table out of a unit test.
(new \ReflectionProperty(User::class, 'volunteerTeamLeaderMemo'))->setValue(null, [1 => false, 2 => false]);

$container = Propel::getServiceContainer();
$container->setAdapterClass('default', SqliteAdapter::class);
$manager = new ConnectionManagerSingle('default');
$manager->setConfiguration(['dsn' => 'sqlite::memory:', 'user' => '', 'password' => '']);
$container->setConnectionManager($manager);
$container->setDefaultDatasource('default');
$container->initDatabaseMaps(['default' => [RoleTableMap::class, UserRoleTableMap::class]]);
$connection = Propel::getConnection('default');
$connection->exec('CREATE TABLE version_ver (ver_ID INTEGER, ver_version TEXT)');
$connection->exec("INSERT INTO version_ver VALUES (1, '7.9.1')");
$connection->exec("CREATE TABLE role_rol (rol_ID INTEGER PRIMARY KEY, rol_Key TEXT, rol_Kind TEXT)");
$connection->exec("CREATE TABLE user_role_uro (uro_usr_ID INTEGER, uro_rol_ID INTEGER)");
$connection->exec("INSERT INTO role_rol VALUES (1, 'legacy-administrator', 'builtin')");
$connection->exec('INSERT INTO user_role_uro VALUES (2, 1)');

$rows = static function (User $user): array {
    $byLabel = [];
    foreach ((new UserPermissionsService())->getEffectivePermissions($user) as $group) {
        foreach ($group['rows'] as $row) {
            $byLabel[$row['label']] = $row;
        }
    }

    return $byLabel;
};

$adminUser = (new User())->setPersonId(2)->setIsOwner(false);
$adminUser->setNew(false);
$admin = $rows($adminUser);
Assert::true($admin['Manage Fundraisers']['granted']);
Assert::null($admin['Manage Fundraisers']['reason']);
Assert::false($admin['Manage Donations and Finance']['granted'], 'a module that is off is off for an administrator too');
Assert::same('Finance is turned off for this church', $admin['Manage Donations and Finance']['reason']);
Assert::false($admin['View events']['granted']);
Assert::same('Events are turned off for this church', $admin['View events']['reason']);
Assert::false($admin['Add and edit events']['granted']);
Assert::same('Events are turned off for this church', $admin['Add and edit events']['reason']);
Assert::true($admin['Manage all ministries']['granted']);
Assert::true($admin['Email people and groups']['granted']);

$member = $rows(PortalMemberUser::forPerson(1));
Assert::false($member['Add people and families']['granted'], 'a portal principal holds no staff permission, whatever its flags say');
Assert::same('Not granted to this account', $member['Add people and families']['reason']);
Assert::same('Not granted to this account', $member['Manage Fundraisers']['reason']);
Assert::same('Finance is turned off for this church', $member['Manage Donations and Finance']['reason']);
Assert::same('Events are turned off for this church', $member['Add and edit events']['reason']);

foreach ([$admin, $member] as $user) {
    foreach ($user as $label => $row) {
        Assert::same($row['granted'], $row['reason'] === null, $label . ': a denied row always says why');
    }
}
