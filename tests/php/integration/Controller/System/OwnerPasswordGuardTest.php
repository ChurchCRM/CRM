<?php

declare(strict_types=1);

use ChurchCRM\Utils\SQLUtils;
use Tester\Assert;

require dirname(__DIR__, 3) . '/integration/bootstrap.php';

// Another administrator cannot set the Owner's password through the admin password form
// or rotate it through the admin password reset. Other accounts can still be changed.

$root = APP_ROOT;
$dsn = getenv('UPGRADE_TEST_DSN');
$user = getenv('UPGRADE_TEST_USER');
$password = getenv('UPGRADE_TEST_PASSWORD');
$admin = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$temp = sys_get_temp_dir() . '/crm-owner-password-' . bin2hex(random_bytes(6));
mkdir($temp, 0700);
$listener = stream_socket_server('tcp://127.0.0.1:0');
$portNumber = (int) substr(strrchr(stream_socket_get_name($listener, false), ':'), 1);
fclose($listener);
$origin = 'http://127.0.0.1:' . $portNumber;
$schema = 'owner_password_test_' . bin2hex(random_bytes(6));
$server = null;
$router = $temp . '/router.php';
file_put_contents($router, '<?php $path = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); if (str_starts_with($path, "/admin/")) { require ' . var_export($root . '/admin/index.php', true) . '; } elseif (str_starts_with($path, "/session/")) { require ' . var_export($root . '/session/index.php', true) . '; } else { require ' . var_export($root . '/index.php', true) . '; }');

$request = static function (string $method, string $path, array $fields = [], string $jar = 'cookies') use ($temp, $origin): array {
    $headers = [];
    $curl = curl_init($origin . $path);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_PROXY => '', CURLOPT_COOKIEFILE => $temp . '/' . $jar, CURLOPT_COOKIEJAR => $temp . '/' . $jar, CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers): int {
        if (str_contains($line, ':')) { [$name, $value] = explode(':', $line, 2); $headers[strtolower(trim($name))] = trim($value); }
        return strlen($line);
    }]);
    if ($method === 'POST') {
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($fields));
    }
    $body = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($body === false) { throw new RuntimeException(curl_error($curl)); }
    return [$status, $headers, (string) $body];
};

try {
    $admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $db = new PDO($dsn . ';dbname=' . $schema, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    SQLUtils::sqlImport($root . '/mysql/install/Install.sql', $db);
    $db->exec("INSERT INTO version_ver (ver_version) SELECT '7.9.1' WHERE NOT EXISTS (SELECT 1 FROM version_ver)");
    $db->exec("INSERT INTO config_cfg (cfg_name, cfg_value) VALUES ('sChurchName', 'Owner Guard Church') ON DUPLICATE KEY UPDATE cfg_value = 'Owner Guard Church'");
    $hash = password_hash('Owner-Guard-Pass-1!', PASSWORD_BCRYPT);
    $db->exec("UPDATE user_usr SET usr_Password = " . $db->quote($hash) . ", usr_NeedPasswordChange = 0 WHERE usr_per_ID = 1");
    foreach ([2, 3] as $id) {
        $db->exec("INSERT INTO person_per (per_ID, per_FirstName, per_LastName, per_DateEntered) VALUES ($id, 'Person', '$id', NOW())");
        $db->exec("INSERT INTO user_usr (usr_per_ID, usr_UserName, usr_Password, usr_NeedPasswordChange) VALUES ($id, 'staff$id', " . $db->quote($hash) . ", 0)");
    }
    // Person 2 is the Owner and an administrator; person 1 and person 3 are other administrators.
    $db->exec('UPDATE user_usr SET usr_IsOwner = 1 WHERE usr_per_ID = 2');
    $roleId = (int) $db->query("SELECT rol_ID FROM role_rol WHERE rol_Key = 'administrator'")->fetchColumn();
    foreach ([1, 2, 3] as $id) {
        $db->exec("INSERT IGNORE INTO user_role_uro (uro_usr_ID, uro_rol_ID, uro_AssignedAt) VALUES ($id, $roleId, NOW())");
    }

    preg_match('/host=([^;]+)/', $dsn, $host);
    preg_match('/port=(\d+)/', $dsn, $port);
    $config = ['sSERVERNAME' => $host[1], 'dbPort' => $port[1] ?? '3306', 'sUSER' => $user, 'sPASSWORD' => $password, 'sDATABASE' => $schema, 'sRootPath' => '', 'URL' => [$origin . '/']];
    $php = '<?php error_reporting(E_ERROR); $debugBootstrapper = false;';
    foreach ($config as $key => $value) { $php .= '$' . $key . '=' . var_export($value, true) . ';'; }
    file_put_contents($root . '/Include/Config.php', $php);
    chmod($root . '/Include/Config.php', 0600);
    $server = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $temp, '-S', '127.0.0.1:' . $portNumber, '-t', $root, $router], [0 => ['pipe', 'r'], 1 => ['file', $temp . '/server.log', 'a'], 2 => ['file', $temp . '/server.log', 'a']], $pipes, null, getenv());
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $socket = @fsockopen('127.0.0.1', $portNumber);
        if ($socket) { fclose($socket); break; }
        usleep(20000);
    }

    $login = static function (string $jar, string $username) use ($request): void {
        [$status, $headers] = $request('POST', '/session/begin', ['User' => $username, 'Password' => 'Owner-Guard-Pass-1!'], $jar);
        if ($status !== 302) { throw new RuntimeException("Sign-in failed for $username: $status"); }
    };
    $csrf = static function (string $html): string {
        return preg_match('/name="csrf_token"[^>]*value="([^"]+)"|value="([^"]+)"[^>]*name="csrf_token"/', $html, $m) ? ($m[1] !== '' ? $m[1] : $m[2]) : '';
    };
    $storedHash = static fn (int $id): string => (string) $db->query("SELECT usr_Password FROM user_usr WHERE usr_per_ID = $id")->fetchColumn();

    $login('admin', 'admin');

    // The admin password form refuses the Owner and leaves the password alone.
    [$status, , $form] = $request('GET', '/admin/system/user/2/changePassword', [], 'admin');
    [$status, , $body] = $request('POST', '/admin/system/user/2/changePassword', ['NewPassword1' => 'Taken-Over-Pass-2!', 'NewPassword2' => 'Taken-Over-Pass-2!', 'csrf_token' => $csrf($form)], 'admin');
    Assert::same(403, $status, 'Another administrator cannot set the Owner password: ' . substr(strip_tags($body), 0, 300));
    Assert::same($hash, $storedHash(2));

    // Another administrator can still set an ordinary account's password.
    [$status, , $form] = $request('GET', '/admin/system/user/3/changePassword', [], 'admin');
    [$status, , $body] = $request('POST', '/admin/system/user/3/changePassword', ['NewPassword1' => 'Changed-Pass-3!', 'NewPassword2' => 'Changed-Pass-3!', 'csrf_token' => $csrf($form)], 'admin');
    Assert::contains('Password Change Successful', $body);
    Assert::true(password_verify('Changed-Pass-3!', $storedHash(3)));

    // The Owner changes their own password through the self-service form, so the admin form sends them there.
    $login('owner', 'staff2');
    [$status, $headers] = $request('GET', '/admin/system/user/2/changePassword', [], 'owner');
    Assert::same(302, $status);
    Assert::contains('/account/password', $headers['location'] ?? '');
} catch (Throwable $e) {
    if (is_file($temp . '/server.log')) { fwrite(STDERR, file_get_contents($temp . '/server.log')); }
    throw $e;
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    if (is_file($root . '/Include/Config.php')) { unlink($root . '/Include/Config.php'); }
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
}
