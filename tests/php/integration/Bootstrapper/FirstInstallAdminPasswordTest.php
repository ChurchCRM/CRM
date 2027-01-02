<?php

declare(strict_types=1);

use ChurchCRM\Utils\SetupOwner;
use Tester\Assert;

require dirname(__DIR__, 2) . '/integration/bootstrap.php';

$root = APP_ROOT;
$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = 'first_install_' . bin2hex(random_bytes(6));
$temp = sys_get_temp_dir() . '/crm-first-install-' . bin2hex(random_bytes(6));
mkdir($temp, 0700);
$router = $temp . '/router.php';
file_put_contents($router, '<?php $_SERVER["SCRIPT_NAME"] = "/external/index.php";
require ' . var_export($root . '/Include/LoadConfigs.php', true) . ';
echo "Application ready";');
preg_match('/host=([^;]+)/', $dsn, $host);
preg_match('/port=(\d+)/', $dsn, $port);
$operatorPassword = 'Operator-Chosen-Admin-42';

$writeConfig = static function (string $origin, bool $installedByWizard) use ($root, $host, $port, $user, $password, $schema): void {
    $config = ['sSERVERNAME' => $host[1], 'dbPort' => $port[1] ?? '3306', 'sUSER' => $user, 'sPASSWORD' => $password, 'sDATABASE' => $schema, 'sRootPath' => '', 'URL' => [$origin . '/'], 'installedByWizard' => $installedByWizard];
    $php = '<?php $debugBootstrapper = false;';
    foreach ($config as $key => $value) {
        $php .= '$' . $key . '=' . var_export($value, true) . ';';
    }
    file_put_contents($root . '/Include/Config.php', $php);
    chmod($root . '/Include/Config.php', 0600);
};

// One built-in server per environment: the operator's variable is fixed when the process starts.
$serve = static function (?string $adminPassword, bool $installedByWizard, string $language = 'en-US') use ($temp, $router, $root, $writeConfig): array {
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    $portNumber = (int) substr(strrchr(stream_socket_get_name($listener, false), ':'), 1);
    fclose($listener);
    $origin = 'http://127.0.0.1:' . $portNumber;
    $writeConfig($origin, $installedByWizard);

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
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_PROXY => '', CURLOPT_HTTPHEADER => ['Accept-Language: ' . $language]]);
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
$adminAccount = static function () use ($admin, $schema): array {
    return $admin->query("SELECT usr_Password, usr_NeedPasswordChange FROM `$schema`.user_usr WHERE usr_per_ID = 1")->fetch(PDO::FETCH_ASSOC);
};
$resetSchema = static function () use ($admin, $schema): void {
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
    $admin->exec("CREATE DATABASE `$schema`");
};

try {
    $resetSchema();
    foreach (['unset' => null, 'blank' => '  ', 'the seeded default' => 'changeme'] as $label => $value) {
        [$status, $body] = $serve($value, false);
        Assert::same(500, $status, "unattended install with CHURCHCRM_ADMIN_PASSWORD $label");
        Assert::contains('CHURCHCRM_ADMIN_PASSWORD', $body, $label);
        Assert::notContains('Application ready', $body, $label);
        Assert::same(0, $tableCount(), "no Admin account exists with CHURCHCRM_ADMIN_PASSWORD $label");
    }

    // The language the shared error layout picks for a French browser on this host (English without the catalog).
    $expectedLanguage = trim((string) shell_exec(sprintf(
        '%s -r %s',
        escapeshellarg(PHP_BINARY),
        escapeshellarg('$_SERVER["HTTP_ACCEPT_LANGUAGE"] = "fr-FR"; require ' . var_export($root . '/vendor/autoload.php', true) . '; require ' . var_export($root . '/system/template.php', true) . '; standaloneActivateLocale(); echo $GLOBALS["standaloneLocale"]["locale"] === "en_US" ? "en" : "fr-FR";')
    )));
    [, $body] = $serve(null, false, 'fr-FR');
    Assert::contains('<html lang="' . $expectedLanguage . '"', $body, 'the page speaks the language of the browser');

    [$status, $body] = $serve($operatorPassword, false);
    Assert::same(200, $status, $body);
    Assert::contains('Application ready', $body);
    $account = $adminAccount();
    Assert::true(password_verify($operatorPassword, $account['usr_Password']), 'Admin signs in with the operator password');
    Assert::false(password_verify('changeme', $account['usr_Password']), 'the seeded default no longer signs in');
    Assert::same(0, (int) $account['usr_NeedPasswordChange'], 'a strong operator password clears the forced change');

    // The variable only guards the install: an installed database keeps serving without it.
    [$status, $body] = $serve(null, false);
    Assert::same(200, $status, $body);
    Assert::same($account, $adminAccount());

    $resetSchema();
    [$status, $body] = $serve(null, true);
    Assert::same(200, $status, $body);
    $account = $adminAccount();
    Assert::true(password_verify('changeme', $account['usr_Password']), 'a wizard install keeps the seeded default for its first sign-in');
    Assert::same(1, (int) $account['usr_NeedPasswordChange']);

    // A database reset hands over the account of whoever ran it, so it needs no operator password.
    $resetSchema();
    Assert::true(SetupOwner::store(['firstName' => 'Olive', 'lastName' => 'Owner', 'email' => 'olive@example.org', 'userName' => 'olive', 'passwordHash' => password_hash($operatorPassword, PASSWORD_BCRYPT)]));
    [$status, $body] = $serve(null, false);
    Assert::same(200, $status, $body);
    Assert::true(password_verify($operatorPassword, $adminAccount()['usr_Password']), 'the reset keeps the Owner password');
} catch (Throwable $e) {
    fwrite(STDERR, (string) @file_get_contents($temp . '/server.log'));
    throw $e;
} finally {
    SetupOwner::clear();
    if (is_file($root . '/Include/Config.php')) {
        unlink($root . '/Include/Config.php');
    }
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
    foreach (glob($temp . '/*') as $path) {
        unlink($path);
    }
    rmdir($temp);
}
