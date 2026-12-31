<?php

declare(strict_types=1);

use ChurchCRM\Authorization\PeopleSettingsAccess;
use ChurchCRM\Slim\Middleware\Request\Auth\AdminAppRoleAuthMiddleware;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$open = static fn (string $path, string $base = '/admin'): bool => AdminAppRoleAuthMiddleware::isFinanceSettingsPath($path, $base);

foreach (['/finance', '/finance/options', '/import/finance', '/api/system/config/iFYMonth', '/api/system/config/iFYMonth/', '/import/finance/summary/' . str_repeat('a', 32)] as $path) {
    Assert::true($open('/admin' . $path), $path);
    Assert::true($open('/crm/admin' . $path, '/crm/admin'), $path);
}

foreach ([
    '', '/', '/system/users', '/system/roles', '/system/backup', '/import', '/import/people', '/financeX', '/finance/../system/users',
    '/api/system/config/sAuthorizationMode', '/api/system/config/sSMTPHost', '/api/system/config/sTaxSignatureStoragePath',
    '/api/system/config/sCanadianReceiptArchivePath', '/api/system/config/iFYMonth/x', "/api/system/config/iFYMonth\n", "/finance\n",
] as $path) {
    Assert::false($open('/admin' . $path), $path);
}

$permission = AdminAppRoleAuthMiddleware::permissionsForPath(...);
$people = ['people.settings.manage'];
$optionLists = ['groups.roles.manage', 'people.settings.manage'];
Assert::same(['communication.log.read'], $permission('/admin/email/log', '/admin'));
Assert::same(['communication.log.read'], $permission('/crm/admin/email/log', '/crm/admin'));
foreach (['/export/csv', '/api/database/people/export/chmeetings'] as $path) {
    Assert::same(['export.people'], $permission('/admin' . $path, '/admin'), $path);
    Assert::same(['export.people'], $permission('/crm/admin' . $path, '/crm/admin'), $path);
}
// The option manager serves group role lists and people lists; the route decides which list (#13818, #14933).
Assert::same($optionLists, $permission('/admin/system/options', '/admin'));
Assert::same($optionLists, $permission('/crm/admin/system/options', '/crm/admin'));
foreach (['POST', 'PATCH', 'DELETE', 'post'] as $method) {
    foreach (['/api/options/12', '/api/options/12/3', '/api/options/12/3/reorder', '/api/options/12/3/default'] as $path) {
        Assert::same($optionLists, $permission('/admin' . $path, '/admin', $method), $method . ' ' . $path);
    }
}
foreach (['/api/options/12', '/api/options/12/3'] as $path) {
    Assert::same([], $permission('/admin' . $path, '/admin'), 'GET ' . $path);
    Assert::same([], $permission('/admin' . $path, '/admin', 'GET'), 'GET ' . $path);
}
foreach (['/api/options', '/api/options/12/3/move', '/api/options/12/3/default/x', '/api/options/x', '/system/options/', '/api/options/2/3/inactive', '/api/options/12/3/directory'] as $path) {
    Assert::same([], $permission('/admin' . $path, '/admin', 'POST'), 'POST ' . $path);
}

// #14933: People Settings and the people lists it links to.
foreach ([
    '/people', '/people/important-dates', '/people/custom-fields', '/people/family-custom-fields',
    '/api/important-date-types', '/api/important-date-types/4',
    '/api/system/custom-fields/person', '/api/system/custom-fields/person/', '/api/system/custom-fields/person/c3',
    '/api/system/custom-fields/family/c2', '/api/system/custom-fields/family/c2/order', '/api/system/custom-fields/person/repair',
    '/properties/person/new', '/properties/family/new', '/properties/12/edit',
    '/api/properties/definitions', '/api/properties/definition/9',
    '/api/options/1/3/inactive', '/api/options/1/3/directory',
    '/api/system/config/sDirRoleHead', '/api/system/config/sDirRoleHead/', '/api/system/config/sConfirm1', '/api/system/config/sDefaultCountry',
] as $path) {
    Assert::same($people, $permission('/admin' . $path, '/admin', 'POST'), $path);
    Assert::same($people, $permission('/crm/admin' . $path, '/crm/admin', 'POST'), $path);
}
foreach ([
    '/people/', '/peoplex', '/people/../system/users', '/people/important-dates/x', '/properties/group/new', '/properties/12/edit/x',
    '/property-types/new', '/api/property-types', '/api/property-types/3', '/api/system/custom-fields/group/c1',
    '/api/system/config/iGradePromotionMonth', '/api/system/config/iGradePromotionDay', '/api/system/config/sChurchName',
    '/api/system/config/sAuthorizationMode', '/api/system/config/iFYMonth', '/api/grades/promotion', '/member-portal', '/settings',
] as $path) {
    Assert::same([], $permission('/admin' . $path, '/admin', 'POST'), $path);
}
// The church address is read-only for people.settings.manage, so "Copy from Church Info" works.
foreach (['sChurchCountry', 'sChurchState', 'sChurchCity', 'sChurchZip'] as $key) {
    foreach (['', '/'] as $slash) {
        $path = '/admin/api/system/config/' . $key . $slash;
        Assert::same($people, $permission($path, '/admin'), $path);
        Assert::same($people, $permission($path, '/admin', 'GET'), $path);
        foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'post'] as $method) {
            Assert::same([], $permission($path, '/admin', $method), $method . ' ' . $path);
        }
    }
    Assert::false(in_array($key, PeopleSettingsAccess::configKeys(), true), $key . ' cannot be changed');
}
Assert::same([], $permission('/admin/api/system/config/sChurchName', '/admin', 'GET'));

Assert::same([], array_intersect(PeopleSettingsAccess::configKeys(), AdminAppRoleAuthMiddleware::FINANCE_SETTINGS), 'people and finance settings do not overlap');
Assert::same([], array_intersect(PeopleSettingsAccess::configKeys(), PeopleSettingsAccess::SECTIONS[PeopleSettingsAccess::ADMIN_ONLY_SECTION]), 'grade promotion stays with administrators');

foreach (['/export', '/email', '/email/log/', '/email/logs', '/email/debug', '/api/email/queue', '/export/csv/', '/export/csvx', '/export/../system/users', '/api/database/reset', '/system/users', ''] as $path) {
    Assert::same([], $permission('/admin' . $path, '/admin'), $path);
}
