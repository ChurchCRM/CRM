<?php

declare(strict_types=1);

use ChurchCRM\Utils\CSRFUtils;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$docRoot = sys_get_temp_dir() . '/churchcrm-setup-token-' . bin2hex(random_bytes(8));
mkdir($docRoot . '/Include', 0700, true);
register_shutdown_function(static function () use ($docRoot): void {
    $configFile = $docRoot . '/Include/Config.php';
    if (is_file($configFile)) {
        unlink($configFile);
    }
    rmdir($docRoot . '/Include');
    rmdir($docRoot);
});
$GLOBALS['CHURCHCRM_SETUP_DOC_ROOT'] = $docRoot;
$GLOBALS['CHURCHCRM_SETUP_ROOT_PATH'] = '';
$configFile = $docRoot . '/Include/Config.php';

$app = AppFactory::create();
require dirname(__DIR__, 4) . '/src/setup/routes/setup.php';

$install = function (array $body) use ($app) {
    $request = (new ServerRequestFactory())->createServerRequest('POST', '/')
        ->withParsedBody($body);

    return $app->handle($request);
};

$valid = [
    'DB_SERVER_NAME' => 'localhost',
    'DB_SERVER_PORT' => '1',
    'DB_NAME' => 'crm',
    'DB_USER' => 'crm',
    'DB_PASSWORD' => 'x',
    'URL' => 'http://localhost/',
    'ROOT_PATH' => '',
    'LOCALE' => 'en_US',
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
