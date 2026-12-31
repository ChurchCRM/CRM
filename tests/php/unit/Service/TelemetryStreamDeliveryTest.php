<?php

/**
 * @phpIni disable_functions=curl_init
 */

declare(strict_types=1);

use ChurchCRM\Service\TelemetryService;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

Assert::false(function_exists('curl_init'));

foreach (['CI', 'CONTINUOUS_INTEGRATION', 'PHP_TEST_DISPOSABLE_DB', 'CHURCHCRM_DISABLE_POSTHOG_TELEMETRY'] as $name) {
    putenv($name);
    unset($_ENV[$name], $_SERVER[$name]);
}
(new ReflectionProperty(TelemetryService::class, 'gitCheckoutOverride'))->setValue(null, false);
(new ReflectionProperty(TelemetryService::class, 'installProfileCache'))->setValue(null, []);
Assert::same('production', TelemetryService::installProfile());

$timeout = new ReflectionMethod(TelemetryService::class, 'captureTimeoutSeconds');
Assert::same(1, $timeout->invoke(null, true));
Assert::same(5, $timeout->invoke(null, false));

$context = (new ReflectionMethod(TelemetryService::class, 'streamCaptureContext'))->invoke(null, '{"event":"heartbeat"}', 5);
Assert::same([
    'method' => 'POST',
    'header' => "Content-Type: application/json\r\n",
    'content' => '{"event":"heartbeat"}',
    'timeout' => 5,
    'ignore_errors' => true,
    'follow_location' => 0,
], $context['http']);
Assert::same(200, (new ReflectionMethod(TelemetryService::class, 'httpStatusFromHeaders'))->invoke(null, [
    'HTTP/1.1 302 Found',
    'HTTP/1.1 200 OK',
]));

$root = sys_get_temp_dir() . '/crm-telemetry-stream-' . bin2hex(random_bytes(4));
mkdir($root);
$listener = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($listener, false);
fclose($listener);
file_put_contents($root . '/collector.php', <<<'PHP'
<?php
$body = file_get_contents('php://input');
file_put_contents(__DIR__ . '/last.json', json_encode([
    'uri' => $_SERVER['REQUEST_URI'] ?? '',
    'method' => $_SERVER['REQUEST_METHOD'] ?? '',
    'type' => $_SERVER['CONTENT_TYPE'] ?? '',
    'body' => $body,
]));
http_response_code((int) file_get_contents(__DIR__ . '/status'));
echo 'ok';
PHP);
file_put_contents($root . '/status', '503');
(new ReflectionProperty(TelemetryService::class, 'captureEndpointOverride'))->setValue(null, 'http://' . $address . '/capture');

$log = $root . '/php-error.log';
ini_set('error_log', $log);
$server = proc_open(
    [PHP_BINARY, '-S', $address, $root . '/collector.php'],
    [1 => ['file', $root . '/server.log', 'a'], 2 => ['file', $root . '/server.log', 'a']],
    $pipes
);
$send = new ReflectionMethod(TelemetryService::class, 'sendNow');
$capture = new ReflectionMethod(TelemetryService::class, 'capture');

try {
    $socket = null;
    for ($attempt = 0; $attempt < 100 && !($socket = @stream_socket_client('tcp://' . $address)); $attempt++) {
        usleep(20000);
    }
    Assert::notSame(false, $socket);
    fclose($socket);

    Assert::false($send->invoke(null, 'heartbeat', [], 'install-stream', false, null));
    Assert::contains('TelemetryService::capture failed: HTTP 503', (string) file_get_contents($log));
    Assert::notContains('install-stream', (string) file_get_contents($log));
    Assert::notContains($address, (string) file_get_contents($log));

    $marker = $root . '/marker';
    $capture->invoke(null, 'heartbeat', [], 'install-stream', false, $marker);
    Assert::false(is_file($marker));

    file_put_contents($root . '/status', '200');
    Assert::true($send->invoke(null, 'heartbeat', [], 'install-stream', false, null));
    $received = json_decode((string) file_get_contents($root . '/last.json'), true, 512, JSON_THROW_ON_ERROR);
    Assert::same('POST', $received['method']);
    Assert::contains('ip=0', $received['uri']);
    Assert::contains('application/json', $received['type']);
    $body = json_decode($received['body'], true, 512, JSON_THROW_ON_ERROR);
    Assert::same('heartbeat', $body['event']);
    Assert::same('install-stream', $body['distinct_id']);
    Assert::same(TelemetryService::POSTHOG_KEY, $body['api_key']);
    Assert::true($body['properties']['$geoip_disable']);

    $capture->invoke(null, 'heartbeat', [], 'install-stream', false, $marker);
    Assert::true(is_file($marker));
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    (new ReflectionProperty(TelemetryService::class, 'captureEndpointOverride'))->setValue(null, null);
}
