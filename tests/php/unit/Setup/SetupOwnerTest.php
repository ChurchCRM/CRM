<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\SetupOwner;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use ChurchCRM\Bootstrapper;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$handover = (new ReflectionProperty(SetupOwner::class, 'path'))->getValue();
register_shutdown_function(static fn () => @unlink($handover));

// The handover holds a bcrypt hash of the password, never the password itself,
// and prints nothing when the web server is asked for it directly.
Assert::true(SetupOwner::store('Grace', 'Owner', 'grace.owner@example.org', 'grace', 'Setup-Owner-2026'));
Assert::notContains('Setup-Owner-2026', file_get_contents($handover));
ob_start();
include $handover;
Assert::same('', ob_get_clean());

$owner = SetupOwner::read();
Assert::same(['Grace', 'Owner', 'grace.owner@example.org', 'grace'], [$owner['firstName'], $owner['lastName'], $owner['email'], $owner['userName']]);
Assert::same(PASSWORD_BCRYPT, password_get_info($owner['passwordHash'])['algo']);

SetupOwner::clear();
Assert::false(file_exists($handover));
Assert::null(SetupOwner::read());

// The wizard refuses an account it cannot create, before it touches the database.
$docRoot = sys_get_temp_dir() . '/crm-setup-owner-route-' . bin2hex(random_bytes(6));
mkdir($docRoot . '/Include', 0700, true);
register_shutdown_function(static function () use ($docRoot): void {
    @unlink($docRoot . '/Include/Config.php');
    rmdir($docRoot . '/Include');
    rmdir($docRoot);
});
$GLOBALS['CHURCHCRM_SETUP_DOC_ROOT'] = $docRoot;
$GLOBALS['CHURCHCRM_SETUP_ROOT_PATH'] = '';
SystemURLs::init('', [], APP_ROOT);
$app = AppFactory::create();
require APP_ROOT . '/setup/routes/setup.php';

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
$rejected = static function (array $changes) use ($app, $valid): array {
    $_SESSION = [];
    $body = array_merge($valid, $changes, ['csrf_token' => CSRFUtils::generateToken()]);
    $response = $app->handle((new ServerRequestFactory())->createServerRequest('POST', '/')->withParsedBody($body));
    if ($response->getStatusCode() !== 400) {
        return [];
    }

    return array_keys(json_decode((string) $response->getBody(), true)['errors']);
};

Assert::same([], $rejected([]));
Assert::same(['OWNER_FIRST_NAME'], $rejected(['OWNER_FIRST_NAME' => '   ']));
Assert::same(['OWNER_LAST_NAME'], $rejected(['OWNER_LAST_NAME' => str_repeat('a', 51)]));
Assert::same(['OWNER_EMAIL'], $rejected(['OWNER_EMAIL' => 'grace.owner']));
Assert::same(['OWNER_USERNAME'], $rejected(['OWNER_USERNAME' => 'gr']));
Assert::same(['OWNER_USERNAME'], $rejected(['OWNER_USERNAME' => 'grace owner']));
Assert::same(['OWNER_PASSWORD_CONFIRM'], $rejected(['OWNER_PASSWORD_CONFIRM' => 'Setup-Owner-2027']));
foreach (['        ', 'short', 'changeme', 'Password', 'grace.owner@example.org', 'GRACEOWNERX'] as $password) {
    $changes = ['OWNER_PASSWORD' => $password, 'OWNER_PASSWORD_CONFIRM' => $password];
    if ($password === 'GRACEOWNERX') {
        $changes['OWNER_USERNAME'] = 'graceownerx';
    }
    Assert::same(['OWNER_PASSWORD'], $rejected($changes), $password);
}
Assert::false(file_exists($handover));
Assert::false(file_exists($docRoot . '/Include/Config.php'));

echo "ok\n";

// A wizard install never keeps the seeded login: without the handover it needs an operator password or a reset.
SetupOwner::clear();
putenv('CHURCHCRM_ADMIN_PASSWORD');
Assert::true(Bootstrapper::wouldKeepSeededLogin(true, null), 'handover lost');
Assert::false(Bootstrapper::wouldKeepSeededLogin(false, null), 'unattended installs are unchanged');
Assert::false(Bootstrapper::wouldKeepSeededLogin(true, ['userName' => 'pat']), 'handover present');
foreach (['  ' => true, 'changeme' => true, 'Operator-Chosen-Admin-42' => false] as $password => $blocked) {
    putenv('CHURCHCRM_ADMIN_PASSWORD=' . $password);
    Assert::same($blocked, Bootstrapper::wouldKeepSeededLogin(true, null), $password);
}
putenv('CHURCHCRM_ADMIN_PASSWORD');

// A reset replaces a leftover handover and lets the next install use the seeded login.
Assert::true(SetupOwner::store('Pat', 'Lee', 'pat@example.com', 'pat', 'A-long-password-1'));
Assert::false(SetupOwner::seededLoginAllowed());
Assert::true(SetupOwner::allowSeededLogin());
Assert::null(SetupOwner::read(), 'the stale account is gone');
Assert::true(SetupOwner::seededLoginAllowed());
Assert::false(Bootstrapper::wouldKeepSeededLogin(true, null), 'after a database reset');
SetupOwner::clear();
Assert::false(SetupOwner::seededLoginAllowed());
