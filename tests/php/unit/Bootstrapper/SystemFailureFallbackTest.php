<?php

declare(strict_types=1);

use ChurchCRM\Bootstrapper;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

// systemFailure() exits, so exercise the plain-HTML fallback it prints when the
// shared error renderer itself fails through the helper that builds that page.
$fallbackHtml = new ReflectionMethod(Bootstrapper::class, 'systemFailureFallbackHtml');

$refreshing = $fallbackHtml->invoke(null, 'Please wait.', 30);
Assert::contains('<meta http-equiv="refresh" content="30">', $refreshing, 'the fallback keeps the outage page retrying');
Assert::contains('<p>Please wait.</p>', $refreshing, 'the fallback still shows the failure message');

$static = $fallbackHtml->invoke(null, 'Please wait.', 0);
Assert::notContains('http-equiv="refresh"', $static, 'no refresh tag is added when no retry was requested');
