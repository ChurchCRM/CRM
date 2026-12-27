<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\MiscUtils;
use Monolog\Level;
use Monolog\LogRecord;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';
(new \ReflectionProperty(TelemetryService::class, 'logDedupeDirectory'))->setValue(null, sys_get_temp_dir() . '/crm-telemetry-test-' . bin2hex(random_bytes(6)));

// Inspect serialized requests without opening a network connection.
function curl_init(string $url): object { return new \stdClass(); }
function curl_setopt_array(object $handle, array $options): bool
{
    $GLOBALS['logPayloads'][] = json_decode($options[CURLOPT_POSTFIELDS], true, 512, JSON_THROW_ON_ERROR)['properties'];
    return true;
}
function curl_exec(object $handle): string { return 'Ok'; }
function curl_getinfo(object $handle, int $option): int { return 200; }

putenv('CHURCHCRM_DISABLE_POSTHOG_TELEMETRY');
putenv('PHP_TEST_DISPOSABLE_DB');
(new \ReflectionProperty(TelemetryService::class, 'gitCheckoutOverride'))->setValue(null, false);
SystemURLs::init('', [], APP_ROOT);
$value = static fn (string $value): object => new class($value) {
    public function __construct(private string $value) {}
    public function getValue(): string { return $this->value; }
};
(new \ReflectionProperty(SystemConfig::class, 'configs'))->setValue(null, [
    'sLanguage' => $value('en_US'),
    'sTelemetryLevel' => $value('default'),
    'sSystemID' => $value('install-id'),
]);

$send = static function (string $message, array $context, Level $level = Level::Error): array {
    $GLOBALS['logPayloads'] = [];
    TelemetryService::captureLogEvent(new LogRecord(new \DateTimeImmutable(), 'app', $level, $message, $context));

    return $GLOBALS['logPayloads'];
};
$exceptionKeys = static fn (array $properties): array => array_values(array_filter(array_keys($properties), static fn (string $key): bool => str_starts_with($key, 'exception_')));

// The page error handler's context.
$file = APP_ROOT . '/ChurchCRM/Service/CustomFieldService.php';
$context = [
    'exception' => \RuntimeException::class,
    'message' => 'Field c7 is missing for ann@example.org',
    'file' => $file,
    'line' => 42,
    'path' => '/people/family/321',
    'trace' => "#0 $file(42): ChurchCRM\\Service\\CustomFieldService->save('Ann Example', 's3cret')\n"
        . "#1 [internal function]: ChurchCRM\\Service\\{closure}('Ann(42): Test')\n"
        . "#2 /srv/private/index.php(7): require_once('/srv/private/x...')\n#3 {main}",
];
[$properties] = $send('MVC error', $context);
Assert::same('MVC error', $properties['message']);
Assert::same('RuntimeException', $properties['exception_class']);
Assert::same('src/ChurchCRM/Service/CustomFieldService.php', $properties['exception_file']);
Assert::same(42, $properties['exception_line']);
Assert::same("src/ChurchCRM/Service/CustomFieldService.php:42\nplugin:7", $properties['exception_trace']);
foreach (['Field c7', 'Ann Example', 'Ann(42)', 's3cret', '/srv/private', '/people/family/321'] as $private) {
    Assert::notContains($private, json_encode($properties, JSON_UNESCAPED_SLASHES));
}

// The same error waits for tomorrow; another one behind the same log message is still sent.
Assert::same([], $send('MVC error', ['message' => 'Field c8 is missing'] + $context));
Assert::count(1, $send('MVC error', ['line' => 43] + $context));

// The API error handler's context.
[$properties] = $send('Could not save', [
    'exception_class' => \PDOException::class,
    'error' => "SQLSTATE[23000]: Duplicate entry 'Ann Example' for key 'usr_UserName'",
    'file' => $file,
    'line' => 9,
    'trace' => implode("\n", array_map(static fn (int $i): string => "#$i $file($i): save()", range(0, 99))),
]);
Assert::same('PDOException', $properties['exception_class']);
Assert::notContains('Duplicate entry', json_encode($properties));
Assert::count(20, explode("\n", $properties['exception_trace']));

// A Throwable logged as it is.
$error = new \LogicException('Broken');
[$properties] = $send('Export failed', ['exception' => $error]);
Assert::same('plugin', $properties['exception_class']);
Assert::same($error->getLine(), $properties['exception_line']);

// The exception's own text can hold any record value, here a stored birth date, so it is never sent.
$error = Assert::exception(static fn (): \DateTimeImmutable => MiscUtils::birthDate('2010', '13', '45'), \Exception::class);
Assert::contains('2010-13-45', $error->getMessage());
[$properties] = $send("Failed to retrieve student's age", ['exception' => $error]);
Assert::same(['exception_class', 'exception_file', 'exception_line', 'exception_trace'], $exceptionKeys($properties));
Assert::notContains('2010-13-45', json_encode($properties));

// Only the class was logged, so only the class is sent.
Assert::same(['exception_class'], $exceptionKeys($send('Import failed', ['exception' => \RuntimeException::class])[0]));

// A path that is not valid UTF-8 must not drop the whole event.
[$properties] = $send('Bad path', ['file' => APP_ROOT . "/caf\xE9.php"] + $context);
Assert::same("src/caf\u{FFFD}.php", $properties['exception_file']);

// Everything else is forwarded as before.
Assert::same([], $exceptionKeys($send('Hook failed', ['exception' => 'Ann Example has no email'])[0]));
Assert::same([], $exceptionKeys($send('Plain error', ['file' => $file, 'line' => 1])[0]));
Assert::same([], $exceptionKeys($send('Only a warning', ['exception' => $error], Level::Warning)[0]));

// A message keeps its fixed part: quoted and bracketed values, numbers, addresses and links stay on the server.
foreach ([
    'Failed to retrieve student\'s age' => 'Failed to retrieve student\'s age',
    'Could not save family "Example" for 42' => 'Could not save family',
    'Import of 12 rows failed: {"name":"Ann"}' => 'Import of # rows failed:',
    "Bad value 'Ann Example' given" => 'Bad value',
    'Mail to ann@example.org failed' => 'Mail to',
] as $logged => $expected) {
    Assert::same($expected, $send($logged, [])[0]['message']);
}
$record = $send('Fields', [])[0];
Assert::false(array_key_exists('correlation_id', $record));
Assert::false(array_key_exists('channel', $record));

// A denied page names the page and the permission it needs, never what the person may do.
[$properties] = $send('User lacks required role', ['route_pattern' => '/deposits/{id}', 'role_name' => 'Finance', 'role_flags' => ['isAdmin' => false], 'user' => 'ann'], Level::Warning);
Assert::same(['/deposits/{id}', 'Finance'], [$properties['route_pattern'], $properties['required_role']]);
Assert::notContains('isAdmin', json_encode($properties));
Assert::notContains('ann', json_encode($properties));

// An uncaught application exception sends its class; PHP's own errors keep their text, which names code.
$fatal = static function (string $message, string $file = '/ChurchCRM/Service/PersonService.php'): array {
    $GLOBALS['logPayloads'] = [];
    TelemetryService::captureFatalError(['type' => E_ERROR, 'message' => $message, 'file' => APP_ROOT . $file, 'line' => 7]);

    return $GLOBALS['logPayloads'][0];
};
Assert::same('Uncaught RuntimeException', $fatal("Uncaught RuntimeException: No address for Ann Example in /x.php:7\nStack trace:\n#0 {main}")['message']);
Assert::same('Uncaught ChurchCRM\\Utils\\SQLImportException', $fatal('Uncaught ChurchCRM\\Utils\\SQLImportException: Ann Example')['message']);
Assert::same('Uncaught TypeError: strlen() expects a string, null given', $fatal('Uncaught TypeError: strlen() expects a string, null given')['message']);
$own = $fatal('Uncaught Error: Ann Example', '/plugins/community/first-church-tools/src/Tool.php');
Assert::same(['plugin', 'plugin'], [$own['message'], $own['file']]);
