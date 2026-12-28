<?php

declare(strict_types=1);

use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$root = dirname(__DIR__, 4);
$script = <<<'CODE'
<?php
namespace ChurchCRM {
    function renderErrorPage(...$args): void
    {
        throw new \RuntimeException('renderer exploded');
    }
}
namespace {
    require $argv[1] . '/src/ChurchCRM/Bootstrapper.php';
    \ChurchCRM\Bootstrapper::systemFailure('Database unavailable', 'Please wait', null, null, (int) $argv[2]);
}
CODE;

foreach ([30, 0] as $retryAfter) {
    $scriptFile = tempnam(sys_get_temp_dir(), 'outage-fallback-');
    file_put_contents($scriptFile, $script);
    $process = proc_open([PHP_BINARY, $scriptFile, $root, (string) $retryAfter], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    Assert::notSame(false, $process, 'the fallback subprocess starts');
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    unlink($scriptFile);

    Assert::same(0, $exitCode, 'systemFailure exits cleanly when the shared renderer throws: ' . $errors);
    if ($retryAfter > 0) {
        Assert::contains('<meta http-equiv="refresh" content="30">', $output);
    } else {
        Assert::notContains('http-equiv="refresh"', $output, 'a zero retry interval renders no refresh meta tag');
    }
    Assert::contains('<title>ChurchCRM Error</title>', $output);
    Assert::contains('Database unavailable', $output);
    Assert::notContains('renderer exploded', $output . $errors);
}
