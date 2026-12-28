<?php

declare(strict_types=1);

use ChurchCRM\Utils\SystemIdentity;
use Tester\Environment;

define('APP_ROOT', getenv('PHP_TEST_APP_ROOT') ?: dirname(__DIR__, 2) . '/src');

foreach ([__DIR__ . '/vendor/autoload.php', APP_ROOT . '/vendor/autoload.php'] as $autoload) {
    if (!is_file($autoload)) {
        throw new RuntimeException('Run npm run build:php and npm run test:php:install before PHP tests.');
    }
    require_once $autoload;
}

// Prefer this checkout when src/vendor is a symlink into another one.
spl_autoload_register(static function (string $class): void {
    $prefix = 'ChurchCRM\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $path = APP_ROOT . '/ChurchCRM/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($path)) {
        require $path;
    }
}, true, true);

(new ReflectionProperty(SystemIdentity::class, 'path'))
    ->setValue(null, sys_get_temp_dir() . '/crm-system-id-' . bin2hex(random_bytes(6)) . '.php');

// GitHub Actions sets CI=true. Telemetry treats that as a test install, so the
// suite starts clean and a test opts in by setting the variable itself.
foreach (['CI', 'CONTINUOUS_INTEGRATION'] as $ciVariable) {
    putenv($ciVariable);
    unset($_ENV[$ciVariable], $_SERVER[$ciVariable]);
}

// Test runs never send telemetry. A test that exercises sending clears this
// and stubs curl in its own namespace.
putenv('CHURCHCRM_DISABLE_POSTHOG_TELEMETRY=1');

Environment::setup();

// Perpl 2.7 and its generated models call spl_object_hash(), which PHP 8.6 deprecates and still runs.
// Remove with the Perpl 2.11 upgrade (#14715).
$previousErrorHandler = set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$previousErrorHandler): bool {
    return ($severity === E_DEPRECATED && str_starts_with($message, 'Function spl_object_hash() is deprecated'))
        || $previousErrorHandler($severity, $message, $file, $line);
});
date_default_timezone_set('UTC');

(new ReflectionProperty(\ChurchCRM\Service\TelemetryService::class, 'logDedupeDirectory'))
    ->setValue(null, sys_get_temp_dir() . '/crm-telemetry-test-' . bin2hex(random_bytes(6)));

/** Writes a gettext `messages.mo` for $locale under $dir, the shape bindtextdomain() reads. */
function writeMessagesCatalog(string $dir, string $locale, array $translations): void
{
    $catalogDir = $dir . '/' . $locale . '/LC_MESSAGES';
    if (!is_dir($catalogDir)) {
        mkdir($catalogDir, 0777, true);
    }
    $entries = ['' => "Content-Type: text/plain; charset=UTF-8\n"] + $translations;
    ksort($entries, SORT_STRING);
    $count = count($entries);
    $ids = implode("\0", array_keys($entries)) . "\0";
    $strings = implode("\0", $entries) . "\0";
    $idsAt = 28 + 16 * $count;
    $stringsAt = $idsAt + strlen($ids);
    $idTable = '';
    $stringTable = '';
    $idPos = 0;
    $stringPos = 0;
    foreach ($entries as $id => $string) {
        $idTable .= pack('VV', strlen((string) $id), $idsAt + $idPos);
        $stringTable .= pack('VV', strlen($string), $stringsAt + $stringPos);
        $idPos += strlen((string) $id) + 1;
        $stringPos += strlen($string) + 1;
    }
    file_put_contents(
        $catalogDir . '/messages.mo',
        pack('V7', 0x950412de, 0, $count, 28, 28 + 8 * $count, 0, 0) . $idTable . $stringTable . $ids . $strings
    );
}

/**
 * Serves the approved plugin registry from a local fixture so no test fetches it from GitHub.
 * Installed plugins are written as core plugins under the fixture document root, which is private
 * to this test process: the install cache under it is never shared with parallel tests.
 *
 * @param list<string> $approvedIds ids in the approved registry
 * @param list<string> $installedIds plugin folders present on disk
 */
function useFixturePluginRegistry(array $approvedIds = [], array $installedIds = []): string
{
    $root = sys_get_temp_dir() . '/crm-plugin-registry-' . bin2hex(random_bytes(6));
    mkdir($root . '/Include', 0700, true);
    register_shutdown_function(static function () use ($root): void {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($root);
    });

    $plugins = array_map(static fn (string $id): array => [
        'id' => $id,
        'name' => $id,
        'version' => '1.0.0',
        'downloadUrl' => "https://example.test/$id.zip",
        'sha256' => str_repeat('a', 64),
        'risk' => 'low',
        'riskSummary' => 'Test entry',
    ], $approvedIds);
    file_put_contents($root . '/registry.json', json_encode(['plugins' => $plugins], JSON_THROW_ON_ERROR));

    foreach ($installedIds as $id) {
        mkdir("$root/plugins/core/$id", 0700, true);
        file_put_contents("$root/plugins/core/$id/plugin.json", json_encode([
            'id' => $id,
            'name' => $id,
            'version' => '1.0.0',
            'mainClass' => 'ExamplePlugin',
        ], JSON_THROW_ON_ERROR));
    }

    putenv('CHURCHCRM_PLUGIN_FIXTURES=' . $root);
    \ChurchCRM\dto\SystemURLs::init('', [], $root);
    \ChurchCRM\Plugin\ApprovedPluginRegistry::reset();
    \ChurchCRM\Utils\InstallCache::forget('plugin-registry');

    return $root;
}
