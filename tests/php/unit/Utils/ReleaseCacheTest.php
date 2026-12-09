<?php

declare(strict_types=1);

use ChurchCRM\dto\ChurchCRMRelease;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\ChurchCRMReleaseManager;
use ChurchCRM\Utils\LoggerUtils;
use Github\Client;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Http\Adapter\Guzzle7\Client as GuzzleAdapter;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$documentRoot = sys_get_temp_dir() . '/release-cache-' . bin2hex(random_bytes(4));
mkdir($documentRoot . '/Include/cache', 0o777, true);
SystemURLs::init('', [], APP_ROOT);
SystemConfig::init([]);
SystemURLs::init('', [], $documentRoot);
$cacheFile = $documentRoot . '/Include/cache/releases.ser';
$retryFile = $cacheFile . '.retry';
$populate = new ReflectionMethod(ChurchCRMReleaseManager::class, 'populateReleases');
$logged = new TestHandler(Level::Warning, bubble: false);
LoggerUtils::getAppLogger()->pushHandler($logged);
$unavailable = new Response(503, ['Content-Type' => 'application/json'], '{"message":"Service unavailable"}');
$recovered = new Response(200, ['Content-Type' => 'application/json'], '{"name":"7.9.1"}');
$http = new MockHandler([$unavailable, $recovered, $unavailable]);
$client = Client::createWithHttpClient(new GuzzleAdapter(new GuzzleClient(['handler' => $http])));

try {
    $cached = serialize([new ChurchCRMRelease(['name' => '7.9.0'])]);
    file_put_contents($cacheFile, $cached);
    Assert::same('7.9.0', (string) $populate->invoke(null, false, $client)[0]);
    Assert::count(3, $http);

    $staleTime = time() - 86400;
    touch($cacheFile, $staleTime);
    $beforeFailure = time();
    Assert::same('7.9.0', (string) $populate->invoke(null, false, $client)[0]);
    Assert::count(2, $http);
    Assert::same($cached, file_get_contents($cacheFile));
    Assert::same($staleTime, filemtime($cacheFile));
    $retryAt = (int) file_get_contents($retryFile);
    Assert::true($retryAt >= $beforeFailure + 900 && $retryAt <= time() + 900);

    Assert::same('7.9.0', (string) $populate->invoke(null, false, $client)[0]);
    $_SESSION = [];
    $update = ChurchCRMReleaseManager::checkSystemUpdateAvailable();
    Assert::same('7.9.0', (string) $update['latestVersion']);
    ChurchCRMReleaseManager::checkForUpdates();
    Assert::same('7.9.0', (string) ChurchCRMReleaseManager::getCachedLatestRelease());
    Assert::same([], $_SESSION);
    Assert::count(2, $http);
    Assert::count(1, $logged->getRecords());
    Assert::true($logged->hasWarning('Failed to fetch latest release from GitHub API'));

    file_put_contents($retryFile, (string) (time() - 1));
    Assert::same('7.9.1', (string) $populate->invoke(null, false, $client)[0]);
    Assert::same('7.9.1', (string) $populate->invoke(null, false, $client)[0]);
    Assert::count(1, $http);

    unlink($cacheFile);
    $logged->clear();
    Assert::same([], $populate->invoke(null, false, $client));
    Assert::same([], $populate->invoke(null, false, $client));
    $_SESSION = [];
    Assert::null(ChurchCRMReleaseManager::checkSystemUpdateAvailable()['latestVersion']);
    Assert::count(0, $http);
    Assert::count(1, $logged->getRecords());
} finally {
    @unlink($cacheFile);
    @unlink($retryFile);
    rmdir($documentRoot . '/Include/cache');
    rmdir($documentRoot . '/Include');
    rmdir($documentRoot);
}
