<?php

declare(strict_types=1);

use ChurchCRM\Authorization\CustomFieldSecurity;
use ChurchCRM\Authorization\PermissionRegistry;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

// The list 5 option ids stored by existing installs read as the permission the V1 switch resolved to.
$stored = [
    1 => 'directory.read',
    2 => 'system.admin',
    3 => 'people.create',
    4 => 'people.update',
    5 => 'people.delete',
    7 => 'groups.manage',
    8 => 'finance.deposits.manage',
    9 => 'notes.read',
];
foreach ($stored as $optionId => $permission) {
    Assert::same($permission, CustomFieldSecurity::permissionFor($optionId));
    Assert::true(CustomFieldSecurity::isKnownOption($optionId));
}

foreach ([null, 0, 6, 999] as $unknown) {
    Assert::same('system.admin', CustomFieldSecurity::permissionFor($unknown));
    Assert::false(CustomFieldSecurity::isKnownOption((int) $unknown));
}

$options = CustomFieldSecurity::options();
foreach (array_keys($options) as $optionId) {
    Assert::notNull(PermissionRegistry::get(CustomFieldSecurity::permissionFor($optionId)));
}
Assert::same(PermissionRegistry::get('directory.read')->description(), $options[CustomFieldSecurity::DEFAULT_OPTION_ID]);
Assert::same(PermissionRegistry::get('families.update')->description(), $options[10]);
Assert::same(count($stored) + 8, count($options));
