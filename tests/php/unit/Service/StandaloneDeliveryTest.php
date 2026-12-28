<?php

declare(strict_types=1);

use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

// A copied reporter, so it reads this collector's address, its own ID file and its own marker folders.
$root = sys_get_temp_dir() . '/crm-standalone-' . bin2hex(random_bytes(6));
mkdir($root . '/src/errors', 0700, true);
mkdir($root . '/src/Include');
mkdir($root . '/tmp');
$listener = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($listener, false);
fclose($listener);
copy(APP_ROOT . '/errors/template.php', $root . '/src/errors/template.php');
copy(APP_ROOT . '/composer.json', $root . '/src/composer.json');
file_put_contents($root . '/src/Include/PostHogProject.php', "<?php\nconst POSTHOG_PROJECT_KEY = 'test';\nconst POSTHOG_PROJECT_HOST = 'http://$address';\n");
file_put_contents($root . '/src/Include/SystemID.php', "<?php\n\nreturn 'install-a';\n");
file_put_contents($root . '/collector.php', '<?php file_put_contents(__DIR__ . "/requests", "x", FILE_APPEND); http_response_code((int) file_get_contents(__DIR__ . "/status"));');
file_put_contents($root . '/report.php', '<?php require __DIR__ . "/src/errors/template.php"; echo json_encode(standaloneReportInstallFailure("config_invalid"));');
$environment = array_diff_key(getenv(), array_flip(['CI', 'CONTINUOUS_INTEGRATION', 'PHP_TEST_DISPOSABLE_DB', 'CHURCHCRM_DISABLE_POSTHOG_TELEMETRY']));
$report = static function (string $tempFolder) use ($root, $environment): array {
    @unlink($root . '/requests');
    $process = proc_open([PHP_BINARY, '-d', 'sys_temp_dir=' . $tempFolder, $root . '/report.php'], [1 => ['pipe', 'w']], $pipes, null, $environment);
    $result = json_decode((string) stream_get_contents($pipes[1]));
    proc_close($process);

    return [$result, strlen((string) @file_get_contents($root . '/requests'))];
};

// Nothing listens yet: a network error leaves the day open.
Assert::same([false, 0], $report($root . '/tmp'));

$server = proc_open([PHP_BINARY, '-S', $address, $root . '/collector.php'], [1 => ['file', $root . '/server.log', 'a'], 2 => ['file', $root . '/server.log', 'a']], $pipes);
try {
    for ($attempt = 0; $attempt < 100 && !($socket = @stream_socket_client('tcp://' . $address)); $attempt++) {
        usleep(20000);
    }
    fclose($socket);

    file_put_contents($root . '/status', '503');
    Assert::same([false, 1], $report($root . '/tmp'));
    file_put_contents($root . '/status', '200');
    Assert::same([true, 1], $report($root . '/tmp'));
    Assert::same([false, 0], $report($root . '/tmp'));

    // An unusable temp folder records the day in the install's cache folder instead.
    $unusable = $root . '/report.php';
    Assert::same([true, 1], $report($unusable));
    Assert::count(1, glob($root . '/src/Include/cache/telemetry/*'));
    Assert::same([false, 0], $report($unusable));
} finally {
    proc_terminate($server);
    proc_close($server);
}
