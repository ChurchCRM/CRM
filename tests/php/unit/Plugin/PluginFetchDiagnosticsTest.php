<?php

declare(strict_types=1);

namespace ChurchCRM\Plugin;

use ChurchCRM\Utils\LoggerUtils;
use Monolog\Handler\TestHandler;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

function file_get_contents(string $filename, bool $useIncludePath, $context): false
{
    trigger_error('HTTP request failed! HTTP/1.1 404 Not Found', E_USER_WARNING);

    return false;
}

function curl_exec(\CurlHandle $handle): bool
{
    return $GLOBALS['curlErrno'] === 0;
}

function curl_getinfo(\CurlHandle $handle, int $option): int
{
    return $GLOBALS['httpStatus'];
}

function curl_errno(\CurlHandle $handle): int
{
    return $GLOBALS['curlErrno'];
}

function curl_error(\CurlHandle $handle): string
{
    return $GLOBALS['curlError'];
}

\useFixturePluginRegistry();
$handler = new TestHandler();
LoggerUtils::getAppLogger()->pushHandler($handler);

ApprovedPluginRegistry::fetchRemoteRegistry();
Assert::false(ApprovedPluginRegistry::isAvailable());
Assert::same([], ApprovedPluginRegistry::all());
$records = $handler->getRecords();
Assert::same('Failed to fetch remote plugin registry', $records[0]->message);
Assert::contains('HTTP/1.1 404 Not Found', $records[0]->context['error']);

$download = new \ReflectionMethod(PluginInstaller::class, 'downloadToTempFile');
foreach ([
    [404, 0, '', 'HTTP 404'],
    [0, CURLE_OPERATION_TIMEDOUT, 'Operation timed out', 'cURL error 28 (Operation timed out)'],
] as [$httpStatus, $curlErrno, $curlError, $reason]) {
    $handler->clear();
    Assert::exception(
        static fn () => $download->invoke(null, 'https://1.1.1.1/plugin.zip'),
        \RuntimeException::class,
        "Plugin download failed ($reason)."
    );
    $records = $handler->getRecords();
    Assert::same('Plugin download failed', $records[0]->message);
    Assert::same([
        'httpStatus' => $httpStatus,
        'curlErrno' => $curlErrno,
        'curlError' => $curlError,
    ], $records[0]->context);
}
