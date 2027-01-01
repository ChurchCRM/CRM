<?php

declare(strict_types=1);

use ChurchCRM\Utils\LoggerUtils;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

/** The loggers LoggerUtils hands out, by name. */
$loggers = static fn (): array => [
    'app' => LoggerUtils::getAppLogger(),
    'slim' => LoggerUtils::getSlimMVCLogger(),
    'auth' => LoggerUtils::getAuthLogger(),
    'csp' => LoggerUtils::getCSPLogger(),
];

$setContainer = static function (?string $value): void {
    unset($_ENV['CHURCHCRM_CONTAINER'], $_SERVER['CHURCHCRM_CONTAINER']);
    putenv($value === null ? 'CHURCHCRM_CONTAINER' : 'CHURCHCRM_CONTAINER=' . $value);
    LoggerUtils::resetAppLoggerLevel();
};

$ofType = static fn (Logger $logger, string $class): array => array_values(array_filter(
    $logger->getHandlers(),
    static fn ($handler): bool => $handler instanceof $class,
));

$stderrStreams = static fn (Logger $logger): array => array_values(array_filter(
    $ofType($logger, StreamHandler::class),
    static fn (StreamHandler $handler): bool => !$handler instanceof RotatingFileHandler && $handler->getUrl() === 'php://stderr',
));

// Outside a container nothing changes: files only.
$setContainer(null);
foreach ($loggers() as $name => $logger) {
    Assert::count(0, $stderrStreams($logger), "$name: no stderr stream outside a container");
    Assert::count(1, $ofType($logger, RotatingFileHandler::class), "$name: file handler outside a container");
}

// A value other than 1 is not a container.
$setContainer('0');
foreach ($loggers() as $name => $logger) {
    Assert::count(0, $stderrStreams($logger), "$name: CHURCHCRM_CONTAINER=0 adds no stderr stream");
}

// In a container each logger also writes to stderr, and keeps its file for the System Logs page.
$setContainer('1');
foreach ($loggers() as $name => $logger) {
    $streams = $stderrStreams($logger);
    $files = $ofType($logger, RotatingFileHandler::class);
    Assert::count(1, $streams, "$name: one stderr stream in a container");
    Assert::count(1, $files, "$name: the file handler is kept in a container");
    Assert::same($files[0]->getLevel(), $streams[0]->getLevel(), "$name: the stream uses the same level as the file");
}

// A new logger set after a reset is not stacked on the old one.
$setContainer('1');
Assert::count(1, $stderrStreams(LoggerUtils::getAppLogger()), 'a reset does not stack a second stderr stream');

// The record really reaches stderr, in the line format the System Logs page filters on.
$probe = static function (?string $container): string {
    $script = 'require ' . var_export(APP_ROOT . '/vendor/autoload.php', true) . ';'
        . 'ChurchCRM\Utils\LoggerUtils::getAppLogger()->warning("container log probe");';
    $env = array_merge(getenv(), ['CHURCHCRM_DISABLE_POSTHOG_TELEMETRY' => '1']);
    unset($env['CHURCHCRM_CONTAINER']);
    if ($container !== null) {
        $env['CHURCHCRM_CONTAINER'] = $container;
    }
    $process = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    proc_close($process);

    return $stderr;
};

Assert::match('%A%.WARNING: container log probe%A%', $probe('1'));
Assert::notContains('container log probe', $probe(null));
