<?php

declare(strict_types=1);

use ChurchCRM\\Portal\\Auth\\PortalSessionMiddleware;
use Tester\\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

Assert::true(PortalSessionMiddleware::isIdleTimestamp(null, 15, 1000), 'a missing last activity is idle');
Assert::false(PortalSessionMiddleware::isIdleTimestamp(100, 0, 100000), 'zero disables the idle timeout');
Assert::false(PortalSessionMiddleware::isIdleTimestamp(1000, 1, 1059), 'activity within the idle limit is not idle');
Assert::false(PortalSessionMiddleware::isIdleTimestamp(1000, 1, 1060), 'activity exactly at the idle limit is not idle');
Assert::true(PortalSessionMiddleware::isIdleTimestamp(1000, 1, 1061), 'activity past the idle limit is idle');
