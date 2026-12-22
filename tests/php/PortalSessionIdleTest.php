<?php

declare(strict_types=1);

use ChurchCRM\Portal\Auth\PortalSessionMiddleware;
use Tester\Assert;
use Tester\TestCase;

require __DIR__ . '/../../src/vendor/autoload.php';
require __DIR__ . '/../../vendor/nette/tester/src/bootstrap.php';

class PortalSessionIdleTest extends TestCase
{
    public function testNullLastActivityIsIdle(): void
    {
        Assert::true(PortalSessionMiddleware::isIdleTimestamp(null, 15, 1000));
    }

    public function testZeroIdleMinutesDisablesIdleTimeout(): void
    {
        Assert::false(PortalSessionMiddleware::isIdleTimestamp(100, 0, 100000));
    }

    public function testWithinIdleLimitIsNotIdle(): void
    {
        Assert::false(PortalSessionMiddleware::isIdleTimestamp(1000, 1, 1059));
    }

    public function testExactlyAtIdleLimitIsNotIdle(): void
    {
        Assert::false(PortalSessionMiddleware::isIdleTimestamp(1000, 1, 1060));
    }

    public function testPastIdleLimitIsIdle(): void
    {
        Assert::true(PortalSessionMiddleware::isIdleTimestamp(1000, 1, 1061));
    }
}

(new PortalSessionIdleTest())->run();
