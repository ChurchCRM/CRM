<?php

declare(strict_types=1);

use ChurchCRM\Utils\CSRFUtils;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$docRoot = sys_get_temp_dir() . '/crm-setup-token-' . bin2hex(random_bytes(6));
mkdir($docRoot . '/Include', 0700, true);
$configFile = $docRoot . '/Include/Config.php';
register_shutdown_function(static function () use ($docRoot, $configFile): void {
    if (is_file($configFile)) {
        unlink($configFile);
    }
    rmdir($docRoot . '/Include');
    rmdir($docRoot);
});
$GLOBALS['CHURCHCRM_SETUP_DOC_ROOT'] = $docRoot;
$GLOBALS['CHURCHCRM_SETUP_ROOT_PATH'] = '';

$app = AppFactory::create();
require APP_ROOT . '/setup/routes/setup.php';

$install = function (array $body) use ($app) {
    $request = (new ServerRequestFactory())->createServerRequest('POST', '/')
        ->withParsedBody($body);

    return $app->handle($request);
};

$valid = [
    'DB_SERVER_NAME' => '127.0.0.1',
    'DB_SERVER_PORT' => '1',
    'DB_NAME' => 'crm',
    'DB_USER' => 'crm',
    'DB_PASSWORD' => 'x',
    'URL' => 'http://localhost/',
    'ROOT_PATH' => '',
    'LOCALE' => 'en_US',
    'OWNER_FIRST_NAME' => 'Grace',
    'OWNER_LAST_NAME' => 'Owner',
    'OWNER_EMAIL' => 'grace.owner@example.org',
    'OWNER_USERNAME' => 'grace',
    'OWNER_PASSWORD' => 'Setup-Owner-2026',
    'OWNER_PASSWORD_CONFIRM' => 'Setup-Owner-2026',
];

$_SESSION = [];
$token = CSRFUtils::generateToken();

$response = $install($valid);
Assert::same(403, $response->getStatusCode());
Assert::false(file_exists($configFile));

$_SESSION = [];
$response = $install($valid + ['csrf_token' => $token]);
Assert::same(403, $response->getStatusCode());
Assert::false(file_exists($configFile));

// A token from this session passes the gate; the unreachable database then stops the install without writing the config.
$_SESSION = [];
$token = CSRFUtils::generateToken();
$response = $install($valid + ['csrf_token' => $token]);
Assert::same(200, $response->getStatusCode());
Assert::contains('"correct":false', (string) $response->getBody());
Assert::false(file_exists($configFile));

echo "ok\n";
