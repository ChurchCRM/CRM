<?php

declare(strict_types=1);

use ChurchCRM\Utils\SQLUtils;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$root = APP_ROOT;
$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'late_rebuild_' . bin2hex(random_bytes(6));
$temp = sys_get_temp_dir() . '/crm-late-rebuild-' . bin2hex(random_bytes(6));
mkdir($temp, 0700);
$listener = stream_socket_server('tcp://127.0.0.1:0');
$portNumber = (int) substr(strrchr(stream_socket_get_name($listener, false), ':'), 1);
fclose($listener);
$origin = 'http://127.0.0.1:' . $portNumber;
$server = null;

// The router drops version_ver, with or without the rebuild lock, when bootstrap
// logs a chosen message for the chosen time. Both points are past the first lock check.
$router = $temp . '/router.php';
file_put_contents($router, '<?php require ' . var_export($root . '/vendor/autoload.php', true) . ';
$_SERVER["SCRIPT_NAME"] = "/external/index.php";
if (isset($_GET["at"])) {
    $logger = new \Monolog\Logger("test", [new \Monolog\Handler\NullHandler()]);
    $logger->pushProcessor(function (\Monolog\LogRecord $record) {
        static $seen = 0;
        static $rebuild = null;
        if (str_starts_with($record->message, $_GET["at"]) && ++$seen === (int) $_GET["occurrence"]) {
            $rebuild = new PDO(' . var_export($dsn . ';dbname=' . $schema, true) . ', ' . var_export($user, true) . ', ' . var_export($password, true) . ', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            if ($_GET["locked"] === "1") {
                $rebuild->query("SELECT GET_LOCK(CONCAT(\'churchcrm-rebuild-\', SHA1(DATABASE())), 0)")->fetchColumn();
            }
            $rebuild->exec("RENAME TABLE version_ver TO version_ver_removed");
        }
        return $record;
    });
    (new ReflectionProperty(\ChurchCRM\Utils\LoggerUtils::class, "appLogger"))->setValue(null, $logger);
}
require ' . var_export($root . '/Include/LoadConfigs.php', true) . ';
echo "Application ready";');

$request = static function (array $query = []) use ($origin): array {
    $headers = [];
    $curl = curl_init($origin . '/?' . http_build_query($query));
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_PROXY => '', CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers): int {
        if (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $headers[strtolower(trim($name))] = trim($value);
        }
        return strlen($line);
    }]);
    $body = curl_exec($curl);
    if ($body === false) {
        throw new RuntimeException(curl_error($curl));
    }
    return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $headers, $body];
};

try {
    $admin->exec("CREATE DATABASE `$schema`");
    $db = new PDO($dsn . ';dbname=' . $schema, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport($root . '/mysql/install/Install.sql', $db);
    $installed = json_decode(file_get_contents($root . '/composer.json'), true)['version'];
    $db->prepare('INSERT INTO version_ver (ver_version, ver_update_start) VALUES (?, NOW())')->execute([$installed]);

    preg_match('/host=([^;]+)/', $dsn, $host);
    preg_match('/port=(\d+)/', $dsn, $port);
    $config = ['sSERVERNAME' => $host[1], 'dbPort' => $port[1] ?? '3306', 'sUSER' => $user, 'sPASSWORD' => $password, 'sDATABASE' => $schema, 'sRootPath' => '', 'URL' => [$origin . '/']];
    $php = '<?php $debugBootstrapper = false;';
    foreach ($config as $key => $value) {
        $php .= '$' . $key . '=' . var_export($value, true) . ';';
    }
    file_put_contents($root . '/Include/Config.php', $php);
    chmod($root . '/Include/Config.php', 0600);

    $server = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'session.save_path=' . $temp, '-S', '127.0.0.1:' . $portNumber, '-t', $root, $router], [0 => ['pipe', 'r'], 1 => ['file', $temp . '/server.log', 'a'], 2 => ['file', $temp . '/server.log', 'a']], $pipes);
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $socket = @fsockopen('127.0.0.1', $portNumber);
        if ($socket) {
            fclose($socket);
            break;
        }
        usleep(20000);
    }

    [$status, , $body] = $request();
    Assert::same(200, $status, $body);
    Assert::contains('Application ready', $body);

    $points = [
        'version lookup late in bootstrap' => ['at' => 'Configuring PHP logs', 'occurrence' => 1],
        'version lookup after bootstrap' => ['at' => 'Checking versions', 'occurrence' => 2],
    ];
    foreach ($points as $label => $point) {
        foreach ([true, false] as $locked) {
            [$status, $headers, $body] = $request($point + ['locked' => (int) $locked]);
            // Fails if the injection point was never reached, so the request saw no rebuild.
            $db->exec('RENAME TABLE version_ver_removed TO version_ver');

            if ($locked) {
                Assert::same(503, $status, "$label during a rebuild");
                Assert::same('5', $headers['retry-after'] ?? null, $label);
                Assert::contains('ChurchCRM is getting ready', $body, $label);
            } else {
                Assert::same(500, $status, "$label with no rebuild keeps normal error handling");
                Assert::notContains('ChurchCRM is getting ready', $body, $label);
            }
        }
    }
} catch (Throwable $e) {
    fwrite(STDERR, (string) @file_get_contents($temp . '/server.log'));
    throw $e;
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    if (is_file($root . '/Include/Config.php')) {
        unlink($root . '/Include/Config.php');
    }
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
    foreach (glob($temp . '/*') as $path) {
        unlink($path);
    }
    rmdir($temp);
}
