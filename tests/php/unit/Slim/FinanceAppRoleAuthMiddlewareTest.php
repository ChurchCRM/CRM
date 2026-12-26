<?php

declare(strict_types=1);

use ChurchCRM\Slim\Middleware\Request\Auth\FinanceAppRoleAuthMiddleware;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

foreach (['/statements/settings', '/api/config/sGivingStatementOpening'] as $path) {
    Assert::true(FinanceAppRoleAuthMiddleware::isSettingsPath('/finance' . $path, '/finance'), $path);
    Assert::true(FinanceAppRoleAuthMiddleware::isSettingsPath('/crm/finance' . $path, '/crm/finance'), $path);
}

foreach ([
    '', '/', '/funds', '/api/funds', '/reports/giving-statements', '/reports/giving-statements/sample', '/statements/settingsX',
    '/statements/settings/../../funds', '/api/config/', '/api/config/x/y', "/statements/settings\n",
] as $path) {
    Assert::false(FinanceAppRoleAuthMiddleware::isSettingsPath('/finance' . $path, '/finance'), $path);
}
