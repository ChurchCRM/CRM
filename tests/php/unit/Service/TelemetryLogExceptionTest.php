<?php

declare(strict_types=1);

namespace ChurchCRM\Service;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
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
$value = static fn (string $value) => new class($value) {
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
        . "#1 [internal function]: ChurchCRM\\Service\\{closure}('Ann Example')\n"
        . "#2 /srv/private/index.php(7): require_once('/srv/private/x...')\n#3 {main}",
];
[$properties] = $send('MVC error', $context);
Assert::same('MVC error', $properties['message']);
Assert::same('RuntimeException', $properties['exception_class']);
Assert::same('Field c7 is missing for [email]', $properties['exception_message']);
Assert::same('src/ChurchCRM/Service/CustomFieldService.php', $properties['exception_file']);
Assert::same(42, $properties['exception_line']);
Assert::same("src/ChurchCRM/Service/CustomFieldService.php:42\nindex.php:7", $properties['exception_trace']);
foreach (['Ann Example', 's3cret', '/srv/private', '/people/family/321'] as $private) {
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
Assert::same('[database error]', $properties['exception_message']);
Assert::count(20, explode("\n", $properties['exception_trace']));

// A Throwable logged as it is.
$error = new \LogicException('Broken');
[$properties] = $send('Export failed', ['exception' => $error]);
Assert::same('LogicException', $properties['exception_class']);
Assert::same('Broken', $properties['exception_message']);
Assert::same($error->getLine(), $properties['exception_line']);

// Absolute paths in a message can name the host's folders or a member's file.
foreach ([
    'A retained original could not be staged at /tmp/receipts-ab12/7.pdf' => 'A retained original could not be staged at [path]',
    "rename('/tmp/a b/x','/srv/O'Brien/y'): Permission denied" => "rename('[path]','[path]'): Permission denied",
    'Unable to read C:\Users\Ann Example\Ann Example.sql' => 'Unable to read [path]',
    'Unable to read D:/crm/dump.sql: denied' => 'Unable to read [path]: denied',
    'Unable to read \\\\nas\share\dump.sql' => 'Unable to read [path]',
    'Unable to read ' . APP_ROOT . '/Include/x.php' => 'Unable to read [path]/Include/x.php',
    'Class ChurchCRM\Service\Foo has no and/or value on 12/24' => 'Class ChurchCRM\Service\Foo has no and/or value on 12/24',
] as $raw => $clean) {
    [$properties] = $send($raw, ['exception' => \RuntimeException::class, 'message' => $raw]);
    Assert::same($clean, $properties['exception_message']);
}

// Only the class was logged, so only the class is sent.
Assert::same(['exception_class'], $exceptionKeys($send('Import failed', ['exception' => \RuntimeException::class])[0]));

// Everything else is forwarded as before.
Assert::same([], $exceptionKeys($send('Hook failed', ['exception' => 'Ann Example has no email'])[0]));
Assert::same([], $exceptionKeys($send('Plain error', ['file' => $file, 'line' => 1])[0]));
Assert::same([], $exceptionKeys($send('Only a warning', ['exception' => $error], Level::Warning)[0]));
