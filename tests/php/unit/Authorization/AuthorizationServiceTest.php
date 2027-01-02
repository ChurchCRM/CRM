<?php

declare(strict_types=1);

use ChurchCRM\Authorization\AccessPrincipal;
use ChurchCRM\Authorization\AuthorizationService;
use ChurchCRM\Authorization\BuiltinRoles;
use ChurchCRM\Authorization\Decision;
use ChurchCRM\Authorization\PermissionRegistry;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$service = new AuthorizationService();
$modulesOn = [
    'bEnabledFinance' => true,
    'bEnabledFundraiser' => true,
    'bEnabledEvents' => true,
];

$staff = static fn (array $roles = [], bool $owner = false, ?array $modules = null, array $ministries = []): AccessPrincipal => new AccessPrincipal(
    false,
    $owner,
    $roles,
    $ministries,
    $modules ?? $modulesOn,
);

$answer = static fn (AccessPrincipal $principal, string $permission): string => $service->decide($principal, $permission)->reason;

Assert::same(Decision::STAFF_BOUNDARY, $answer(new AccessPrincipal(true, false, ['administrator'], [], $modulesOn), 'system.admin'));
Assert::false($service->canReadDirectory(new AccessPrincipal(true, false, [], [], $modulesOn)));
Assert::true($service->canReadDirectory($staff()));

Assert::same(Decision::NO_GRANT, $answer($staff(), 'people.delete'));
Assert::same(Decision::GRANTED, $answer($staff(['people.edit']), 'people.update'));
Assert::same(Decision::NO_GRANT, $answer($staff(['people.edit']), 'people.delete'));

Assert::same(Decision::GRANTED, $answer($staff(['groups.manage']), 'groups.manage'));
Assert::same(Decision::NO_GRANT, $answer($staff(['groups.manage']), 'finance.deposits.manage'));

Assert::same(
    Decision::FEATURE_OFF,
    $answer($staff(['finance'], false, ['bEnabledFinance' => false]), 'finance.deposits.manage'),
);
Assert::same(
    Decision::FEATURE_OFF,
    $answer($staff([], true, ['bEnabledFinance' => false]), 'finance.deposits.manage'),
);
Assert::same(Decision::GRANTED, $answer($staff([], true, ['bEnabledFinance' => false]), 'system.admin'));

Assert::same(Decision::SCOPE_REQUIRED, $answer($staff(['ministries.manage-mine']), 'ministries.manage'));
Assert::same(Decision::GRANTED, $answer($staff(['ministries.manage-mine'], false, null, [12]), 'ministries.manage'));
$modulesOff = ['bEnabledFinance' => false, 'bEnabledFundraiser' => false, 'bEnabledEvents' => false];
Assert::same(Decision::GRANTED, $answer($staff(['ministries.manage-all'], false, $modulesOff, [12]), 'ministries.manage'));

Assert::same(Decision::UNKNOWN_CAPABILITY, $answer($staff(['legacy-administrator']), 'not.a.permission'));
Assert::same(Decision::GRANTED, $answer($staff(['legacy-administrator']), 'export.people'));
Assert::same(Decision::GRANTED, $answer($staff(['administrator']), 'people.delete'));

// A person with several roles gets everything each of them allows.
$both = $staff(['pastor', 'administrator']);
foreach (PermissionRegistry::keys() as $permission) {
    $alone = array_map(static fn (string $role): string => $answer($staff([$role]), $permission), ['pastor', 'administrator']);
    Assert::same(in_array(Decision::GRANTED, $alone, true), $answer($both, $permission) === Decision::GRANTED, $permission);
}
Assert::same(Decision::GRANTED, $answer($both, 'notes.create'));
Assert::same(Decision::GRANTED, $answer($both, 'system.admin'));
Assert::same(Decision::NO_GRANT, $answer($both, 'finance.reports.read'));
Assert::same(Decision::GRANTED, $answer($staff(['administrator']), 'places.manage'));
Assert::same(Decision::NO_GRANT, $answer($staff(['administrator']), 'notes.private.read'));
Assert::same(Decision::GRANTED, $answer($staff(['administrator']), 'email.settings.manage'));
Assert::same(Decision::GRANTED, $answer($staff(['legacy-administrator']), 'email.settings.manage'));
Assert::same(Decision::GRANTED, $answer($staff([], true), 'email.settings.manage'));
Assert::same(Decision::GRANTED, $answer($staff(['email.settings']), 'email.settings.manage'));
Assert::same(Decision::NO_GRANT, $answer($staff(['email.settings']), 'system.admin'));
Assert::same(Decision::NO_GRANT, $answer($staff(['email']), 'email.settings.manage'));
Assert::same(Decision::GRANTED, $answer($staff([BuiltinRoles::PLACES_MANAGER]), 'places.manage'));
Assert::same(Decision::NO_GRANT, $answer($staff([BuiltinRoles::PLACES_MANAGER]), 'roles.assign'));

$financeOff = ['bEnabledFinance' => false, 'bEnabledFundraiser' => true];
$fundraiserOff = ['bEnabledFinance' => true, 'bEnabledFundraiser' => false];
$coreAdministrator = ['administrator'];
$legacyAdministrator = ['legacy-administrator'];

foreach (['finance.deposits.manage', 'fundraisers.manage'] as $moduleGrant) {
    Assert::same(Decision::NO_GRANT, $answer($staff($coreAdministrator), $moduleGrant));
    Assert::same(Decision::GRANTED, $answer($staff($legacyAdministrator), $moduleGrant));
}
Assert::same(Decision::FEATURE_OFF, $answer($staff($legacyAdministrator, false, $financeOff), 'finance.deposits.manage'));
Assert::same(Decision::FEATURE_OFF, $answer($staff($legacyAdministrator, false, $fundraiserOff), 'fundraisers.manage'));
Assert::same(Decision::FEATURE_OFF, $answer($staff([], true, $fundraiserOff), 'fundraisers.manage'));
