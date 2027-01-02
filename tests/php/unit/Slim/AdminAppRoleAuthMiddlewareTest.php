<?php

declare(strict_types=1);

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
Assert::same(['communication.log.read'], $permission('/admin/email/log', '/admin'));
Assert::same(['communication.log.read'], $permission('/crm/admin/email/log', '/crm/admin'));
foreach (['/export/csv', '/api/database/people/export/chmeetings'] as $path) {
    Assert::same(['export.people'], $permission('/admin' . $path, '/admin'), $path);
    Assert::same(['export.people'], $permission('/crm/admin' . $path, '/crm/admin'), $path);
}
Assert::same(['groups.roles.manage', 'groups.settings.manage'], $permission('/admin/system/options', '/admin'));
Assert::same(['groups.roles.manage', 'groups.settings.manage'], $permission('/crm/admin/system/options', '/crm/admin'));
foreach (['POST', 'PATCH', 'DELETE', 'post'] as $method) {
    foreach (['/api/options/12', '/api/options/12/3', '/api/options/12/3/reorder', '/api/options/12/3/default'] as $path) {
        Assert::same(['groups.roles.manage', 'groups.settings.manage'], $permission('/admin' . $path, '/admin', $method), $method . ' ' . $path);
    }
}
foreach (['/api/options/12', '/api/options/12/3'] as $path) {
    Assert::null($permission('/admin' . $path, '/admin'), 'GET ' . $path);
    Assert::null($permission('/admin' . $path, '/admin', 'GET'), 'GET ' . $path);
}
foreach (['/api/options', '/api/options/12/3/move', '/api/options/12/3/default/x', '/api/options/x', '/system/options/'] as $path) {
    Assert::null($permission('/admin' . $path, '/admin', 'POST'), 'POST ' . $path);
}
Assert::same(['groups.roles.manage', 'groups.settings.manage'], $permission('/admin/system/options', '/admin'));
Assert::same(['groups.roles.manage', 'groups.settings.manage'], $permission('/crm/admin/system/options', '/crm/admin'));
foreach (['POST', 'PATCH', 'DELETE', 'post'] as $method) {
    foreach (['/api/options/12', '/api/options/12/3', '/api/options/12/3/reorder', '/api/options/12/3/default'] as $path) {
        Assert::same(['groups.roles.manage', 'groups.settings.manage'], $permission('/admin' . $path, '/admin', $method), $method . ' ' . $path);
    }
}
foreach (['/api/options/12', '/api/options/12/3'] as $path) {
    Assert::null($permission('/admin' . $path, '/admin'), 'GET ' . $path);
    Assert::null($permission('/admin' . $path, '/admin', 'GET'), 'GET ' . $path);
}
foreach (['/api/options', '/api/options/12/3/move', '/api/options/12/3/default/x', '/api/options/x', '/system/options/'] as $path) {
    Assert::null($permission('/admin' . $path, '/admin', 'POST'), 'POST ' . $path);
}
Assert::same('email.settings.manage', $permission('/admin/email', '/admin'));
Assert::same('email.settings.manage', $permission('/crm/admin/email', '/crm/admin', 'POST'));
foreach (['bEnabledEmail', 'sEmailPreheader', 'iDoNotEmailPropertyId'] as $name) {
    Assert::same('email.settings.manage', $permission('/admin/api/system/config/' . $name, '/admin'), $name);
    Assert::same('email.settings.manage', $permission('/admin/api/system/config/' . $name . '/', '/admin', 'POST'), $name);
}
foreach (['sSMTPHost', 'sSMTPPass', 'iSMTPTimeout', 'sSMTPUser', 'bSMTPAuth', 'sPHPMailerSMTPSecure', 'bPHPMailerAutoTLS', 'sToEmailAddress', 'bEnableDepositPostedNotification', 'sChurchName', 'sAuthorizationMode', 'bEnableBirthdayEmails', 'sChurchEmail', 'sLastBirthdayEmailRunDate'] as $name) {
    Assert::null($permission('/admin/api/system/config/' . $name, '/admin'), $name);
}
foreach (['/export', '/email/', '/email/log/', '/email/logs', '/email/debug', '/api/email/queue', '/export/csv/', '/export/csvx', '/export/../system/users', '/api/database/reset', '/system/users', '/person-merge', '/family-merge', '/api/person-merge', '/api/person-merge/preview', '/api/family-merge', '/api/family-merge/preview', ''] as $path) {
    Assert::null($permission('/admin' . $path, '/admin'), $path);
    Assert::false($open('/admin' . $path), $path);
}
