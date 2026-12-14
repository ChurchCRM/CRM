<?php

declare(strict_types=1);

use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

// Nothing listens on port 1, so the first connection fails and the process prints the failure page and exits.
putenv('CRM_AUTOLOAD=' . APP_ROOT . '/vendor/autoload.php');
$script = <<<'PHP'
    require getenv('CRM_AUTOLOAD');
    ChurchCRM\Bootstrapper::init('127.0.0.1', 1, '<b>admin</b>', 'secret', 'churchcrm', '', false, []);
    PHP;
$page = (string) shell_exec(sprintf(
    '%s -d error_log=%s -r %s',
    escapeshellarg(PHP_BINARY),
    escapeshellarg((string) tempnam(sys_get_temp_dir(), 'crm-connection-failure-')),
    escapeshellarg($script)
));

Assert::contains('Database Connection Failed', $page);
Assert::contains('card-status-top bg-danger', $page, 'the page uses the shared error layout');
Assert::notContains('127.0.0.1', substr($page, (int) strpos($page, 'issues/new')), 'the public issue link names no server');
foreach (['127.0.0.1', '<b>admin</b>', '&lt;b&gt;admin', 'secret', 'MySQL'] as $detail) {
    Assert::notContains($detail, substr($page, 0, (int) strpos($page, 'issues/new')), "the page does not show '$detail'");
}
Assert::contains('ChurchCRM could not', $page, 'the page gives a plain-language reason');

$issueLink = substr($page, (int) strpos($page, 'issues/new'));
Assert::contains('href="https://docs.churchcrm.io/administration/logging-and-diagnostics"', $page, 'the page links the logging docs');
Assert::contains(rawurlencode('https://docs.churchcrm.io/administration/logging-and-diagnostics'), $issueLink, 'the issue report links the logging docs');
