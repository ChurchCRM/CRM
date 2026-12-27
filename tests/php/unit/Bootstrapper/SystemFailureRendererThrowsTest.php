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
    \ChurchCRM\Bootstrapper::systemFailure('Database unavailable', 'Please wait', null, null, 30);
}
CODE;

$scriptFile = tempnam(sys_get_temp_dir(), 'outage-fallback-');
file_put_contents($scriptFile, $script);
$process = proc_open([PHP_BINARY, $scriptFile, $root], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
Assert::notSame(false, $process, 'the fallback subprocess starts');
fclose($pipes[0]);
$output = stream_get_contents($pipes[1]);
fclose($pipes[1]);
$errors = stream_get_contents($pipes[2]);
fclose($pipes[2]);
$exitCode = proc_close($process);
unlink($scriptFile);

Assert::same(0, $exitCode, 'systemFailure exits cleanly when the shared renderer throws: ' . $errors);
Assert::contains('<meta http-equiv="refresh" content="30">', $output, 'the static fallback keeps the outage page retrying');
Assert::contains('<title>ChurchCRM Error</title>', $output, 'the static fallback is a complete outage page');
Assert::contains('Database unavailable', $output, 'the static fallback shows the failure message');
Assert::notContains('renderer exploded', $output, 'the renderer failure is not leaked to the outage page');
