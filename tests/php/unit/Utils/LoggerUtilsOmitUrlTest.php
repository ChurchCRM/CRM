<?php

declare(strict_types=1);

use ChurchCRM\Utils\LoggerUtils;
use Monolog\Handler\TestHandler;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

// A completed password reset is logged from the token-bearing URL itself, so
// those records must keep the raw reset link out of the app and auth logs
// while keeping the correlation ID that ties the records together.
$_SERVER['REQUEST_URI'] = '/session/forgot-password/set/secret-reset-token';
LoggerUtils::resetAppLoggerLevel();

foreach (['app' => LoggerUtils::getAppLogger(), 'auth' => LoggerUtils::getAuthLogger()] as $name => $logger) {
    $handler = new TestHandler();
    $logger->pushHandler($handler);

    $logger->warning('probe with token url', ['userId' => 7, LoggerUtils::OMIT_URL => true]);
    $record = $handler->getRecords()[0];
    Assert::same('', $record->extra['url'], "$name: token-bearing URL omitted");
    Assert::false(isset($record->context[LoggerUtils::OMIT_URL]), "$name: flag not left in context");
    Assert::same(7, $record->context['userId'], "$name: other context kept");
    Assert::notSame('', $record->extra['correlation_id'] ?? '', "$name: correlation ID kept");

    $logger->warning('probe without flag');
    Assert::same(
        '/session/forgot-password/set/secret-reset-token',
        $handler->getRecords()[1]->extra['url'],
        "$name: URL still logged when the flag is absent",
    );
}
