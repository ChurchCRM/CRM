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

$permission = AdminAppRoleAuthMiddleware::permissionForPath(...);
Assert::same('communication.log.read', $permission('/admin/email/log', '/admin'));
Assert::same('communication.log.read', $permission('/crm/admin/email/log', '/crm/admin'));
foreach (['/export/csv', '/api/database/people/export/chmeetings'] as $path) {
    Assert::same('export.people', $permission('/admin' . $path, '/admin'), $path);
    Assert::same('export.people', $permission('/crm/admin' . $path, '/crm/admin'), $path);
}
foreach (['/export', '/email', '/email/log/', '/email/logs', '/email/debug', '/api/email/queue', '/export/csv/', '/export/csvx', '/export/../system/users', '/api/database/reset', '/system/users', ''] as $path) {
    Assert::null($permission('/admin' . $path, '/admin'), $path);
}
