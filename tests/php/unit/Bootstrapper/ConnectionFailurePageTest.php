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
Assert::contains('The database server is not answering', $page, 'the page names a server outage as the likely cause');
Assert::contains('<meta http-equiv="refresh" content="30">', $page, 'the page tries again on its own');
Assert::notContains('Check the database server address and port', $page, 'setup advice stays in the setup wizard');

$issueLink = substr($page, (int) strpos($page, 'issues/new'));
Assert::contains('href="https://docs.churchcrm.io/administration/logging-and-diagnostics"', $page, 'the page links the logging docs');
Assert::contains(rawurlencode('https://docs.churchcrm.io/administration/logging-and-diagnostics'), $issueLink, 'the issue report links the logging docs');

// Lint runs before the release catalogs are compiled, so supply the real French keys when needed.
$catalogRoot = APP_ROOT . '/locale/textdomain';
$catalog = $catalogRoot . '/fr_FR/LC_MESSAGES/messages.mo';
$translations = json_decode(file_get_contents(APP_ROOT . '/locale/i18n/fr_FR.json'), true);
if (!is_file($catalog)) {
    writeMessagesCatalog($catalogRoot, 'fr_FR', array_filter($translations, is_string(...)));
    register_shutdown_function(static function () use ($catalog): void {
        unlink($catalog);
    });
}
$localizedScript = '$_SERVER["HTTP_ACCEPT_LANGUAGE"] = "fr-FR";' . $script;
$localizedPage = (string) shell_exec(sprintf(
    '%s -d error_log=%s -r %s',
    escapeshellarg(PHP_BINARY),
    escapeshellarg((string) tempnam(sys_get_temp_dir(), 'crm-connection-failure-')),
    escapeshellarg($localizedScript)
));
// The page reads translations through the LANGUAGE variable under whichever OS locale it can set.
// Probe that same path here, so a host whose gettext cannot do this (macOS without fr_FR) asserts English.
$probeDir = sys_get_temp_dir() . '/crm-connection-failure-probe-' . getmypid();
writeMessagesCatalog($probeDir, 'yy_PROBE', ['Hello' => 'Ola']);
rename($probeDir . '/yy_PROBE/LC_MESSAGES/messages.mo', $probeDir . '/yy_PROBE/LC_MESSAGES/probe.mo');
bindtextdomain('probe', $probeDir);
putenv('LANGUAGE=yy_PROBE');
$messagesLocale = setlocale(LC_MESSAGES, 'fr_FR.UTF-8', 'fr_FR.utf8', 'fr_FR', 'en_US.UTF-8', 'en_US.utf8', 'en_GB.UTF-8', 'en_GB.utf8');
putenv('LC_ALL');
putenv('LC_MESSAGES=' . $messagesLocale);
$hostTranslates = dgettext('probe', 'Hello') === 'Ola';
putenv('LANGUAGE');
putenv('LC_MESSAGES');
unlink($probeDir . '/yy_PROBE/LC_MESSAGES/probe.mo');
rmdir($probeDir . '/yy_PROBE/LC_MESSAGES');
rmdir($probeDir . '/yy_PROBE');
rmdir($probeDir);

if ($hostTranslates) {
    Assert::contains('<html lang="fr-FR" dir="ltr"', $localizedPage);
    Assert::contains('Échec de la connexion à la base de données', $localizedPage);
} else {
    Assert::contains('Database Connection Failed', $localizedPage);
}
