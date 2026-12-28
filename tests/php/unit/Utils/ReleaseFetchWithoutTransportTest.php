<?php

/**
 * @phpIni allow_url_fopen=0
 * @phpIni disable_functions=curl_init,curl_exec,curl_multi_exec
 */

declare(strict_types=1);

use ChurchCRM\dto\Prerequisite;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\AppIntegrityService;
use ChurchCRM\Utils\ChurchCRMReleaseManager;
use ChurchCRM\Utils\LoggerUtils;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

Assert::false(function_exists('curl_init'));
Assert::same('0', ini_get('allow_url_fopen'));

$documentRoot = sys_get_temp_dir() . '/release-transport-' . bin2hex(random_bytes(4));
mkdir($documentRoot . '/Include/cache', 0o777, true);
SystemURLs::init('', [], APP_ROOT);
SystemConfig::init([]);
SystemURLs::init('', [], $documentRoot);
$logged = new TestHandler(Level::Warning, bubble: false);
LoggerUtils::getAppLogger()->pushHandler($logged);

try {
    ChurchCRMReleaseManager::checkForUpdates();
    $update = ChurchCRMReleaseManager::checkSystemUpdateAvailable();
    Assert::false($update['available']);
    Assert::null($update['latestVersion']);
    Assert::true($logged->hasWarning('Failed to fetch releases from GitHub API'));

    $preview = new ReflectionMethod(ChurchCRMReleaseManager::class, 'fetchAllStableReleasesForPreview');
    Assert::same([], $preview->invoke(null));
    Assert::true($logged->hasWarning('Failed to fetch all releases for preview'));

    $curl = array_find(AppIntegrityService::getPhpPrerequisites(), fn (Prerequisite $check): bool => $check->getId() === 'curl');
    Assert::false($curl->isPrerequisiteMet());
    Assert::false($curl->isBlocking());
    Assert::contains('cURL', $curl->getWarningMessage());
} finally {
    foreach (glob($documentRoot . '/Include/cache/{,.}*', GLOB_BRACE) as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    rmdir($documentRoot . '/Include/cache');
    rmdir($documentRoot . '/Include');
    rmdir($documentRoot);
}
