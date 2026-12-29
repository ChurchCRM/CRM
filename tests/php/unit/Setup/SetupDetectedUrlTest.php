<?php

declare(strict_types=1);

use Slim\Factory\AppFactory;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$app = AppFactory::create();
require APP_ROOT . '/setup/routes/setup.php';

$proxies = '10.0.0.0/8';
$http = ['HTTP_HOST' => 'crm.example.org', 'SERVER_PORT' => '80'];

Assert::same(
    'http://crm.example.org/',
    setup_detected_url('', $http, null, ''),
    'a plain request is http',
);
Assert::same(
    'http://crm.example.org/churchcrm/',
    setup_detected_url('/churchcrm', $http, null, ''),
    'the install path is part of the address',
);
Assert::same(
    'https://crm.example.org/',
    setup_detected_url('', ['HTTP_HOST' => 'crm.example.org', 'HTTPS' => 'on'], null, ''),
    'HTTPS on is https',
);
Assert::same(
    'http://crm.example.org/',
    setup_detected_url('', ['HTTP_HOST' => 'crm.example.org', 'SERVER_PORT' => '443'], null, ''),
    'port 443 alone is not https',
);
Assert::same(
    'https://crm.example.org/',
    setup_detected_url('', ['HTTP_HOST' => 'crm.example.org', 'REMOTE_ADDR' => '10.0.0.2', 'HTTP_X_FORWARDED_PROTO' => 'https'], null, $proxies),
    'a trusted proxy forwarding https is https',
);
Assert::same(
    'http://crm.example.org/',
    setup_detected_url('', ['HTTP_HOST' => 'crm.example.org', 'REMOTE_ADDR' => '203.0.113.7', 'HTTP_X_FORWARDED_PROTO' => 'https'], null, $proxies),
    'an untrusted proxy cannot choose https',
);
Assert::same(
    'https://public.example.org/',
    setup_detected_url('/churchcrm', $http, 'https://public.example.org', ''),
    'CHURCHCRM_URL wins and gains a trailing slash',
);
Assert::same(
    'https://public.example.org/crm/',
    setup_detected_url('', $http, 'https://public.example.org/crm/', ''),
    'a path in CHURCHCRM_URL is kept when the value is a config URL',
);
Assert::same(
    'http://crm.example.org/',
    setup_detected_url('', $http, 'ftp://public.example.org/', ''),
    'a CHURCHCRM_URL the app would reject falls back to the request',
);
Assert::same(
    'http://localhost/',
    setup_detected_url('', [], null, ''),
    'a request without a host falls back to localhost',
);
