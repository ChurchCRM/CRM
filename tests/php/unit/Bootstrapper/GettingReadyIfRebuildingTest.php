<?php

declare(strict_types=1);

use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$autoload = APP_ROOT . '/vendor/autoload.php';
$bootstrapperFile = APP_ROOT . '/ChurchCRM/Bootstrapper.php';
$run = static function (string $script): array {
    $process = proc_open(
        [PHP_BINARY, '-d', 'display_errors=0', '-r', $script],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    Assert::true(is_resource($process));
    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);

    return [$exit, $stdout, $stderr];
};

$stubs = <<<'PHP'
namespace ChurchCRM\Utils {
    class VersionUtils
    {
        public static \Throwable $error;
        public static function getDBVersion(): string
        {
            throw self::$error;
        }
        public static function getInstalledVersion(): string
        {
            return '1.0.0';
        }
    }
    class SchemaRebuildLock
    {
        public static bool $held = false;
        public static ?\Throwable $error = null;
        public static function isHeld(): bool
        {
            if (self::$error !== null) {
                throw self::$error;
            }
            return self::$held;
        }
    }
}
PHP;

// 1. Original lookup fails AND subsequent lock check fails separately:
//    the original bootstrap exception must propagate instead of the lock-check error.
$scriptFailBoth = $stubs . ' namespace { require ' . var_export($autoload, true) . ';'
    . 'require ' . var_export($bootstrapperFile, true) . ';'
    . '$handler = new \Monolog\Handler\TestHandler();'
    . '$logger = new \Monolog\Logger("test", [$handler]);'
    . '(new \ReflectionProperty(\ChurchCRM\Bootstrapper::class, "bootStrapLogger"))->setValue(null, $logger);'
    . '\ChurchCRM\Utils\VersionUtils::$error = new \RuntimeException("original lookup failed");'
    . '\ChurchCRM\Utils\SchemaRebuildLock::$error = new \RuntimeException("lock check failed");'
    . 'try {'
    . '    \ChurchCRM\Bootstrapper::isDBCurrent();'
    . '    echo "NO_EXCEPTION";'
    . '} catch (\Throwable $e) {'
    . '    echo $e->getMessage() . "|warn=" . ($handler->hasWarningThatContains("Could not check schema rebuild lock: lock check failed") ? "yes" : "no");'
    . '} }';
[$exit, $stdout, $stderr] = $run($scriptFailBoth);
Assert::same(0, $exit, $stderr);
Assert::same('original lookup failed|warn=yes', $stdout, 'original lookup exception must propagate and lock check failure must log a warning');

// 2. Original lookup fails and lock IS held: CLI rebuild exit path (75) still fires.
$scriptHeld = $stubs . ' namespace { require ' . var_export($autoload, true) . ';'
    . 'require ' . var_export($bootstrapperFile, true) . ';'
    . '\ChurchCRM\Utils\VersionUtils::$error = new \RuntimeException("original lookup failed");'
    . '\ChurchCRM\Utils\SchemaRebuildLock::$held = true;'
    . '\ChurchCRM\Bootstrapper::isDBCurrent(); }';
[$exitHeld, , $stderrHeld] = $run($scriptHeld);
Assert::same(75, $exitHeld, 'confirmed active rebuild still exits with rebuild code 75 in CLI mode');
Assert::contains('rebuilding its database', $stderrHeld);

// 3. Original lookup fails and lock is NOT held: original exception propagates without warning.
$scriptNotHeld = $stubs . ' namespace { require ' . var_export($autoload, true) . ';'
    . 'require ' . var_export($bootstrapperFile, true) . ';'
    . '$handler = new \Monolog\Handler\TestHandler();'
    . '$logger = new \Monolog\Logger("test", [$handler]);'
    . '(new \ReflectionProperty(\ChurchCRM\Bootstrapper::class, "bootStrapLogger"))->setValue(null, $logger);'
    . '\ChurchCRM\Utils\VersionUtils::$error = new \RuntimeException("original lookup failed");'
    . '\ChurchCRM\Utils\SchemaRebuildLock::$held = false;'
    . 'try {'
    . '    \ChurchCRM\Bootstrapper::isDBCurrent();'
    . '    echo "NO_EXCEPTION";'
    . '} catch (\Throwable $e) {'
    . '    echo $e->getMessage() . "|warn=" . ($handler->hasWarningRecords() ? "yes" : "no");'
    . '} }';
[$exitClear, $stdoutClear, $stderrClear] = $run($scriptNotHeld);
Assert::same(0, $exitClear, $stderrClear);
Assert::same('original lookup failed|warn=no', $stdoutClear, 'normal failure with no rebuild preserves original exception with no lock warning');

// 4. Original lookup fails, lock check fails, AND logger throws:
//    falls back to error_log() and still propagates the original bootstrap exception.
$scriptLoggerThrows = $stubs . ' namespace { require ' . var_export($autoload, true) . ';'
    . 'require ' . var_export($bootstrapperFile, true) . ';'
    . '$handler = new class extends \Monolog\Handler\AbstractProcessingHandler { protected function write(\Monolog\LogRecord $record): void { throw new \RuntimeException("logger broken"); } };'
    . '$logger = new \Monolog\Logger("test", [$handler]);'
    . '(new \ReflectionProperty(\ChurchCRM\Bootstrapper::class, "bootStrapLogger"))->setValue(null, $logger);'
    . '\ChurchCRM\Utils\VersionUtils::$error = new \RuntimeException("original lookup failed");'
    . '\ChurchCRM\Utils\SchemaRebuildLock::$error = new \RuntimeException("lock check failed");'
    . 'try {'
    . '    \ChurchCRM\Bootstrapper::isDBCurrent();'
    . '    echo "NO_EXCEPTION";'
    . '} catch (\Throwable $e) {'
    . '    echo $e->getMessage();'
    . '} }';
[$exitLogErr, $stdoutLogErr, $stderrLogErr] = $run($scriptLoggerThrows);
Assert::same(0, $exitLogErr, $stderrLogErr);
Assert::same('original lookup failed', $stdoutLogErr, 'logger failure must not mask the original bootstrap exception');
Assert::contains('Could not check schema rebuild lock: lock check failed', $stderrLogErr);
Assert::contains('log failed: logger broken', $stderrLogErr);
