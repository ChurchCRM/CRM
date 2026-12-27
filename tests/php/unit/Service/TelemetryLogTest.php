<?php

declare(strict_types=1);

use ChurchCRM\Plugin\ApprovedPluginRegistry;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\TelemetryService;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

Assert::same('Ordinary warning.', TelemetryService::scrubLogMessage('Ordinary warning.'));
Assert::same('Email [email] failed', TelemetryService::scrubLogMessage('Email first.last+tag@example.org failed'));
Assert::same('Email [email] failed', TelemetryService::scrubLogMessage("Email o'brien@example.org failed"));
Assert::same('Query failed: [database error]', TelemetryService::scrubLogMessage("Query failed: SQLSTATE[42S02]: Base table not found: 1146 Table 'churchcrm_dev.email_log_eml' doesn't exist"));
Assert::same('Query failed: [database error]', TelemetryService::scrubLogMessage("Query failed: SQLSTATE[42S02]: Table churchcrm_dev.email_log_eml missing. Retry later."));
Assert::same('Insert failed: [database error]', TelemetryService::scrubLogMessage("Insert failed: SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'Dr. Smith' for key 'usr_UserName'"));
Assert::same('[database error]', TelemetryService::scrubLogMessage("SQLSTATE[42000]: Syntax error\nSELECT * FROM churchcrm_dev.email_log_eml"));
Assert::same('[database error]', TelemetryService::scrubLogMessage('SQLSTATE[42000]: private.table failed. SQLSTATE[23000]: other.table failed.'));
Assert::same(str_repeat('é', 500), TelemetryService::scrubLogMessage(str_repeat('é', 501)));

Assert::same('src/ChurchCRM/Foo.php', TelemetryService::relativeSourcePath('/var/www/html/src/ChurchCRM/Foo.php', '/var/www/html/src'));
Assert::same('Foo.php', TelemetryService::relativeSourcePath('/elsewhere/Foo.php', '/var/www/html/src'));
Assert::same('E_ERROR', TelemetryService::fatalErrorTypeName(E_ERROR));
Assert::same('OTHER', TelemetryService::fatalErrorTypeName(E_WARNING));
Assert::noError(static fn () => TelemetryService::captureFatalError(['type' => E_WARNING, 'message' => 'x', 'file' => 'f', 'line' => 1]));
Assert::noError(static fn () => TelemetryService::captureFatalError(null));

// An uncaught error's message embeds its stack trace, and with
// zend.exception_ignore_args=0 the Bootstrapper::init() frame carries the
// database username and password. Neither may reach the telemetry payload:
// captureFatalError() sends scrubFatalMessage() as the payload message.
$fatalMessage = "Uncaught Error: Database connection failed in /var/www/html/src/Include/Bootstrapper.php:42\n"
    . "Stack trace:\n"
    . "#0 /var/www/html/src/Include/Bootstrapper.php(42): ChurchCRM\\Bootstrapper::init('churchcrm_user', 's3cret-db-password', 'localhost')\n"
    . "#1 /var/www/html/src/Include/LoadConfigs.php(20): require_once('/var/www/html/src/Include/Bootstrapper.php')\n"
    . "#2 {main}\n"
    . '  thrown in /var/www/html/src/Include/Bootstrapper.php on line 42';
$scrubbedFatal = TelemetryService::scrubFatalMessage($fatalMessage);
Assert::false(str_contains($scrubbedFatal, 's3cret-db-password'));
Assert::false(str_contains($scrubbedFatal, 'churchcrm_user'));
Assert::false(str_contains($scrubbedFatal, 'Stack trace'));
Assert::false(str_contains($scrubbedFatal, 'Bootstrapper::init'));
Assert::true(str_contains($scrubbedFatal, 'Uncaught Error: Database connection failed'));

// Custom/unapproved plugin exception sources are replaced with generic 'plugin' labels.
$registry = new ReflectionProperty(ApprovedPluginRegistry::class, 'cache');
$registry->setValue(null, []);
$exceptionProps = new ReflectionMethod(TelemetryService::class, 'exceptionProperties');
$srcRoot = dirname(__DIR__, 4) . '/src';
$coreProps = $exceptionProps->invoke(null, [
    'exception_class' => \RuntimeException::class,
    'file' => $srcRoot . '/ChurchCRM/Service/PersonService.php',
    'line' => 42,
    'trace' => "#0 {$srcRoot}/ChurchCRM/Service/PersonService.php(42): run()\n#1 {$srcRoot}/plugins/community/secret-custom-plugin/src/Route.php(12): handle()",
]);
Assert::same(\RuntimeException::class, $coreProps['exception_class']);
Assert::same('src/ChurchCRM/Service/PersonService.php', $coreProps['exception_file']);
Assert::same("src/ChurchCRM/Service/PersonService.php:42\nplugin:12", $coreProps['exception_trace']);

$pluginProps = $exceptionProps->invoke(null, [
    'exception_class' => \RuntimeException::class,
    'file' => $srcRoot . '/plugins/community/secret-custom-plugin/src/Route.php',
    'line' => 12,
    'trace' => "#0 {$srcRoot}/plugins/community/secret-custom-plugin/src/Route.php(12): handle()",
]);
Assert::same('plugin', $pluginProps['exception_class']);
Assert::same('plugin', $pluginProps['exception_file']);
Assert::same('plugin:12', $pluginProps['exception_trace']);

// An approved plugin keeps its source only when the installed copy is the approved one.
$entry = ['downloadUrl' => 'https://example.org/approved.zip', 'sha256' => str_repeat('a', 64)];
$registry->setValue(null, ['approved-plugin' => $entry, 'flagged-plugin' => $entry, 'changed-plugin' => $entry]);
$sourceOf = static function (string $plugin, array $settings) use ($exceptionProps, $srcRoot): string {
    (new ReflectionProperty(SystemConfig::class, 'configs'))->setValue(null, array_map(static fn (string $value): object => new class($value) {
        public function __construct(private string $value) {}
        public function getValue(): string { return $this->value; }
    }, $settings));

    return $exceptionProps->invoke(null, ['exception_class' => \RuntimeException::class, 'file' => $srcRoot . "/plugins/community/$plugin/src/Route.php", 'line' => 3])['exception_file'];
};
$provenance = json_encode(['source' => 'registry'] + $entry, JSON_THROW_ON_ERROR);
Assert::same('src/plugins/community/approved-plugin/src/Route.php', $sourceOf('approved-plugin', ['plugin.approved-plugin.unverified' => '0', 'plugin.approved-plugin.provenance' => $provenance]));
Assert::same('plugin', $sourceOf('flagged-plugin', ['plugin.flagged-plugin.unverified' => '1', 'plugin.flagged-plugin.provenance' => $provenance]));
Assert::same('plugin', $sourceOf('changed-plugin', ['plugin.changed-plugin.unverified' => '0', 'plugin.changed-plugin.provenance' => json_encode(['source' => 'registry', 'sha256' => str_repeat('b', 64)] + $entry, JSON_THROW_ON_ERROR)]));

// Bundled libraries ship with the release, so their exceptions are named.
Assert::same('PHPMailer\\PHPMailer\\Exception', $exceptionProps->invoke(null, ['exception_class' => \PHPMailer\PHPMailer\Exception::class, 'file' => $srcRoot . '/vendor/phpmailer/phpmailer/src/PHPMailer.php', 'line' => 1])['exception_class']);

// Without a cached registry the source is masked, not fetched.
$emptyRoot = sys_get_temp_dir() . '/crm-no-registry-' . bin2hex(random_bytes(6));
SystemURLs::init('', [], $emptyRoot);
$registry->setValue(null, null);
Assert::false((new ReflectionMethod(TelemetryService::class, 'isApprovedCommunityPlugin'))->invoke(null, 'uncached-plugin'));
Assert::null($registry->getValue());
