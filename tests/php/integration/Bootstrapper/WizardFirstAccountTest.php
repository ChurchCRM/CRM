<?php

declare(strict_types=1);

use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$root = APP_ROOT;
$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'first_account_' . bin2hex(random_bytes(6));
$temp = sys_get_temp_dir() . '/crm-first-account-' . bin2hex(random_bytes(6));
mkdir($temp, 0700);
$router = $temp . '/router.php';
file_put_contents($router, '<?php $_SERVER["SCRIPT_NAME"] = "/external/index.php";
require ' . var_export($root . '/Include/LoadConfigs.php', true) . ';
echo "Application ready";');
preg_match('/host=([^;]+)/', $dsn, $host);
preg_match('/port=(\d+)/', $dsn, $port);
$handover = $root . '/Include/SetupOwner.php';
$chosen = 'Chosen-In-The-Wizard-42';
$operatorPassword = 'Operator-Chosen-Admin-42';

// One built-in server per request: the operator's variable is fixed when the process starts.
$serve = static function (?string $adminPassword = null) use ($temp, $router, $root, $host, $port, $user, $password, $schema): array {
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    $portNumber = (int) substr(strrchr(stream_socket_get_name($listener, false), ':'), 1);
    fclose($listener);
    $origin = 'http://127.0.0.1:' . $portNumber;

    $config = ['sSERVERNAME' => $host[1], 'dbPort' => $port[1] ?? '3306', 'sUSER' => $user, 'sPASSWORD' => $password, 'sDATABASE' => $schema, 'sRootPath' => '', 'URL' => [$origin . '/'], 'installedByWizard' => true];
    $php = '<?php $debugBootstrapper = false;';
    foreach ($config as $key => $value) {
        $php .= '$' . $key . '=' . var_export($value, true) . ';';
    }
    file_put_contents($root . '/Include/Config.php', $php);
    chmod($root . '/Include/Config.php', 0600);

    $env = getenv();
    unset($env['CHURCHCRM_ADMIN_PASSWORD']);
    if ($adminPassword !== null) {
        $env['CHURCHCRM_ADMIN_PASSWORD'] = $adminPassword;
    }
    $server = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'session.save_path=' . $temp, '-S', '127.0.0.1:' . $portNumber, '-t', $root, $router], [0 => ['pipe', 'r'], 1 => ['file', $temp . '/server.log', 'a'], 2 => ['file', $temp . '/server.log', 'a']], $pipes, null, $env);
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $socket = @fsockopen('127.0.0.1', $portNumber);
        if ($socket) {
            fclose($socket);
            break;
        }
        usleep(20000);
    }

    $curl = curl_init($origin . '/');
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '']);
    $body = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    proc_terminate($server);
    proc_close($server);
    if ($body === false) {
        throw new RuntimeException(curl_error($curl));
    }

    return [$status, $body];
};

$tableCount = static function () use ($admin, $schema): int {
    $statement = $admin->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ?');
    $statement->execute([$schema]);

    return (int) $statement->fetchColumn();
};
$account = static function () use ($admin, $schema): array {
    return $admin->query("SELECT usr_Password, usr_NeedPasswordChange FROM `$schema`.user_usr WHERE usr_per_ID = 1")->fetch(PDO::FETCH_ASSOC);
};
$resetSchema = static function () use ($admin, $schema): void {
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
    $admin->exec("CREATE DATABASE `$schema`");
};
$store = static function (array $values) use ($handover): void {
    file_put_contents($handover, "<?php\n\nreturn " . var_export($values, true) . ";\n");
};

try {
    $resetSchema();
    foreach (['lost' => null, 'lost, seeded operator password' => 'changeme'] as $label => $value) {
        [$status, $body] = $serve($value);
        Assert::same(500, $status, $label);
        Assert::contains('Include/Config.php', $body, $label);
        Assert::same(0, $tableCount(), "nothing is installed: $label");
    }
    $store(['garbage' => true]);
    Assert::same(500, $serve()[0], 'an unusable handover');
    Assert::same(0, $tableCount());

    $store(['firstName' => 'Pat', 'lastName' => 'Lee', 'email' => 'pat@example.com', 'userName' => 'pat', 'passwordHash' => password_hash($chosen, PASSWORD_DEFAULT)]);
    [$status, $body] = $serve();
    Assert::same(200, $status, $body);
    Assert::true(password_verify($chosen, $account()['usr_Password']));
    Assert::false(is_file($handover), 'the handover is deleted');

    // An installed database keeps serving with no handover.
    Assert::same(200, $serve()[0]);

    // After a database reset the seeded login comes back, with its forced change.
    $resetSchema();
    $store(['seededLogin' => true]);
    [$status, $body] = $serve();
    Assert::same(200, $status, $body);
    Assert::true(password_verify('changeme', $account()['usr_Password']));
    Assert::same(1, (int) $account()['usr_NeedPasswordChange']);
    Assert::false(is_file($handover));

    $resetSchema();
    [$status, $body] = $serve($operatorPassword);
    Assert::same(200, $status, $body);
    Assert::true(password_verify($operatorPassword, $account()['usr_Password']));
} catch (Throwable $e) {
    fwrite(STDERR, (string) @file_get_contents($temp . '/server.log'));
    throw $e;
} finally {
    foreach ([$root . '/Include/Config.php', $handover] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
    foreach (glob($temp . '/*') as $path) {
        unlink($path);
    }
    rmdir($temp);
}
