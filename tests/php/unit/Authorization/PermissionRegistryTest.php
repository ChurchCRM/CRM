<?php

declare(strict_types=1);

use ChurchCRM\Authorization\BuiltinRoles;
use ChurchCRM\Authorization\Decision;
use ChurchCRM\Authorization\EffectiveGrant;
use ChurchCRM\Authorization\PermissionDefinition;
use ChurchCRM\Authorization\PermissionRegistry;
use ChurchCRM\Authorization\Scope;
use ChurchCRM\Portal\Permissions\Decision as PortalDecision;
use ChurchCRM\Portal\Permissions\EffectiveGrant as PortalEffectiveGrant;
use ChurchCRM\Portal\Permissions\PortalScope;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

Assert::same('ordinary', PermissionDefinition::ORDINARY);
Assert::same('sensitive', PermissionDefinition::SENSITIVE);
Assert::same('all', BuiltinRoles::SCOPE_ALL);
Assert::same('my-ministries', BuiltinRoles::SCOPE_MY_MINISTRIES);

$catalog = [
    ['directory.read', null, 'ordinary'],
    ['people.create', null, 'ordinary'],
    ['families.create', null, 'ordinary'],
    ['cart.to-family', null, 'ordinary'],
    ['people.update', null, 'ordinary'],
    ['families.update', null, 'ordinary'],
    ['people.properties.assign', null, 'ordinary'],
    ['whycame.update', null, 'ordinary'],
    ['people.verify', null, 'ordinary'],
    ['groups.member-properties.update', null, 'ordinary'],
    ['people.delete', null, 'ordinary'],
    ['families.delete', null, 'ordinary'],
    ['groups.manage', null, 'ordinary'],
    ['groups.properties.manage', null, 'ordinary'],
    ['sundayschool.manage', null, 'ordinary'],
    ['sundayschool.events.manage', 'bEnabledEvents', 'ordinary'],
    ['finance.deposits.manage', 'bEnabledFinance', 'sensitive'],
    ['finance.pledges.manage', 'bEnabledFinance', 'sensitive'],
    ['finance.reports.read', 'bEnabledFinance', 'sensitive'],
    ['finance.settings.manage', 'bEnabledFinance', 'ordinary'],
    ['fundraisers.manage', 'bEnabledFundraiser', 'ordinary'],
    ['ministries.access', null, 'ordinary'],
    ['ministries.manage', null, 'ordinary'],
    ['ministries.settings.manage', null, 'ordinary'],
    ['notes.read', null, 'ordinary'],
    ['notes.create', null, 'ordinary'],
    ['events.read', 'bEnabledEvents', 'ordinary'],
    ['events.create', 'bEnabledEvents', 'ordinary'],
    ['calendars.manage', 'bEnabledEvents', 'ordinary'],
    ['places.manage', null, 'ordinary'],
    ['email.mailto', null, 'ordinary'],
    ['email.settings.manage', null, 'ordinary'],
    ['system.admin', null, 'ordinary'],
    ['system.backup', null, 'sensitive'],
    ['roles.assign', null, 'ordinary'],
    ['export.people', null, 'sensitive'],
    ['communication.log.read', null, 'sensitive'],
    ['notes.private.read', null, 'sensitive'],
    ['groups.roles.manage', null, 'ordinary'],
    ['groups.settings.manage', null, 'ordinary'],
    ['people.register.update', null, 'ordinary'],
    ['people.register.read', null, 'sensitive'],
];

$keys = [];
foreach ($catalog as [$key, $module, $sensitivity]) {
    $definition = PermissionRegistry::get($key);
    Assert::type(PermissionDefinition::class, $definition, $key);
    Assert::same($key, $definition->key, $key);
    Assert::same($module, $definition->module, $key);
    Assert::same($sensitivity, $definition->sensitivity, $key);
    Assert::same(in_array($key, ['system.backup', 'sundayschool.events.manage', 'email.settings.manage', 'ministries.settings.manage'], true) ? '7.10.0' : '7.9.0', $definition->since, $key);
    $keys[] = $key;
}

Assert::same($keys, PermissionRegistry::keys());
foreach (PermissionRegistry::all() as $key => $definition) {
    Assert::notSame('', trim($definition->description()), $key);
}
Assert::null(PermissionRegistry::get('not.a.permission'));
Assert::null(PermissionRegistry::get('People.Create'));

// V1 predicate => the built-in role and the registry keys that stand in for it.
$v1 = [
    'isAddRecordsEnabled' => ['people.add', ['people.create', 'families.create', 'cart.to-family']],
    'isEditRecordsEnabled' => ['people.edit', ['people.update', 'families.update', 'people.properties.assign', 'whycame.update', 'people.verify', 'groups.member-properties.update', 'people.register.update', 'people.register.read']],
    'isDeleteRecordsEnabled' => ['people.delete', ['people.delete', 'families.delete']],
    'isManageGroupsEnabled' => ['groups.manage', ['groups.manage', 'groups.properties.manage', 'sundayschool.manage']],
    'isFinanceEnabled' => ['finance', ['finance.deposits.manage', 'finance.pledges.manage', 'finance.reports.read']],
    'isManageFundraisersEnabled' => ['fundraisers.manage', ['fundraisers.manage']],
    'isManageMinistriesEnabled' => ['ministries.manage-all', ['ministries.access', 'ministries.manage']],
    'isManageMyMinistriesEnabled' => ['ministries.manage-mine', ['ministries.access', 'ministries.manage']],
    'isNotesEnabled' => ['notes', ['notes.read', 'notes.create']],
    'isAddEventEnabled' => ['events.add', ['events.create', 'calendars.manage']],
    'isEmailEnabled' => ['email', ['email.mailto']],
];

foreach ($v1 as $predicate => [$role, $permissions]) {
    foreach ($permissions as $permission) {
        Assert::notNull(PermissionRegistry::get($permission), $predicate . ' ' . $permission);
    }
    Assert::same($permissions, array_column(BuiltinRoles::areaGrants($role), 'permission'), $predicate);
}

Assert::same(
    [
        ['permission' => 'ministries.access', 'scope' => 'all'],
        ['permission' => 'ministries.manage', 'scope' => 'my-ministries'],
        ['permission' => 'ministries.settings.manage', 'scope' => 'all'],
    ],
    BuiltinRoles::grants('ministries.manage-mine'),
);

foreach (BuiltinRoles::all() as $role => $grants) {
    if ($role === 'ministries.manage-mine') {
        continue;
    }
    foreach ($grants as $grant) {
        Assert::same('all', $grant['scope'], $role . ' ' . $grant['permission']);
    }
}

Assert::same(PermissionRegistry::keys(), array_column(BuiltinRoles::grants('legacy-administrator'), 'permission'));

$held = static fn (string $role): array => array_column(BuiltinRoles::grants($role), 'permission');
foreach (['office-staff', 'pastor'] as $job) {
    foreach (['system.admin', 'system.backup', 'roles.assign', 'notes.private.read', 'finance.deposits.manage', 'people.delete'] as $permission) {
        Assert::notContains($permission, $held($job), $job);
    }
}
Assert::same(
    ['finance.deposits.manage', 'finance.pledges.manage', 'finance.reports.read', 'fundraisers.manage', 'notes.read', 'notes.create', 'notes.private.read'],
    array_values(array_diff(PermissionRegistry::keys(), $held('administrator'))),
    'an administrator does everything except money and notes',
);
Assert::contains('finance.settings.manage', $held('finance-manager'));
Assert::same(['ministries.settings.manage'], $held('ministries.settings'));
Assert::notContains('ministries.settings.manage', $held('ministries.manage-all'));
Assert::notContains('finance.settings.manage', $held('finance'));
Assert::contains('email.settings.manage', $held('administrator'));
Assert::contains('email.settings.manage', $held('legacy-administrator'));
Assert::same(['email.settings.manage'], $held('email.settings'));
foreach (['office-staff', 'pastor', 'email', 'email.log', 'finance-manager'] as $role) {
    Assert::notContains('email.settings.manage', $held($role), $role);
}
Assert::contains('export.people', $held('office-staff'));
Assert::contains('export.people', $held('pastor'));
Assert::notContains('notes.read', $held('office-staff'));
Assert::same(['notes.read'], $held('notes.view'));
Assert::same([], array_diff($held('office-staff'), $held('pastor')), 'in a small church the pastor also runs the office');
Assert::same(['notes.read', 'notes.create'], array_values(array_diff($held('pastor'), $held('office-staff'))));
Assert::same(['places.manage'], array_column(BuiltinRoles::grants(BuiltinRoles::PLACES_MANAGER), 'permission'));
foreach (array_keys(BuiltinRoles::all()) as $role) {
    $editsPeople = in_array('people.update', $held($role), true);
    Assert::same($editsPeople, in_array('people.register.update', $held($role), true), $role . ' records register entries exactly when it edits people');
    Assert::same($editsPeople, in_array('people.register.read', $held($role), true), $role . ' opens the register exactly when it edits people');
}

$scope = new PortalScope(Scope::TEAM, 8);
Assert::same(Scope::TEAM, $scope->type);
Assert::same(8, $scope->id);
Assert::true($scope->equals(PortalScope::team(8)));
Assert::true(Scope::team(8)->equals($scope));
Assert::type(Scope::class, PortalScope::none());

$grant = new PortalEffectiveGrant('portal.family.view', PortalScope::family(4), EffectiveGrant::SOURCE_GIVEN, 'Given');
Assert::type(EffectiveGrant::class, $grant);
$decision = PortalDecision::allow($grant);
Assert::type(Decision::class, $decision);
Assert::type(PortalDecision::class, $decision);
Assert::true($decision->allowed);
Assert::same(Decision::GRANTED, $decision->reason);
Assert::false(PortalDecision::deny(Decision::NO_GRANT)->allowed);
