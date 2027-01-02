<?php

declare(strict_types=1);

use ChurchCRM\Utils\ContentSecurityPolicy;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$merged = ContentSecurityPolicy::mergePluginOrigins([
    ['script-src' => ['https://js.stripe.com'], 'frame-src' => ['https://js.stripe.com', 'https://*.paypal.com']],
    ['script-src' => ['https://js.stripe.com', 'https://checkout.example.org:8443']],
    'not-an-array',
]);
Assert::same(['https://js.stripe.com', 'https://checkout.example.org:8443'], $merged['script-src']);
Assert::same(['https://js.stripe.com', 'https://*.paypal.com'], $merged['frame-src']);

$rejected = ContentSecurityPolicy::mergePluginOrigins([[
    'default-src' => ['https://a.example.org'],
    'frame-ancestors' => ['https://a.example.org'],
    'script-src' => ["'unsafe-inline'", '*', 'http://a.example.org', 'https://a.example.org; script-src *', "https://a.example.org\r\nX-Evil: 1", 'https://a b.example.org'],
]]);
Assert::same([], $rejected);
