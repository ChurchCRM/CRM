<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Plugin\PluginManager;
use ChurchCRM\Slim\RouteCache;
use ChurchCRM\Utils\VersionUtils;
use Psr\Http\Message\ResponseInterface;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$root = sys_get_temp_dir() . '/crm-route-cache-' . bin2hex(random_bytes(8));
mkdir($root);
SystemURLs::init('', [], $root);
$version = new ReflectionProperty(VersionUtils::class, 'cachedVersion');
$plugins = new ReflectionProperty(PluginManager::class, 'loadedPlugins');
$version->setValue(null, '1.0.0');

function createApp(string $basePath, bool $pluginRoute = false): \Slim\App
{
    $app = AppFactory::create();
    $app->setBasePath($basePath);
    if ($pluginRoute) {
        $app->get('/plugins/example', fn ($request, $response) => $response->withStatus(201));
    }
    $app->get('/cart/{id}', fn ($request, $response) => $response->withStatus(204));
    $app->addRoutingMiddleware();
    RouteCache::configure($app);
    return $app;
}

try {
    $app = createApp('/api');
    $file = $app->getRouteCollector()->getCacheFile();
    Assert::true(is_file($file));
    touch($file, 100);

    $warm = createApp('/api');
    Assert::same($file, $warm->getRouteCollector()->getCacheFile());
    $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/cart/123');
    Assert::same(204, $warm->handle($request)->getStatusCode());
    clearstatcache(true, $file);
    Assert::same(100, filemtime($file));

    $plugins->setValue(null, ['example' => new stdClass()]);
    $enabled = createApp('/api', true);
    Assert::notSame($file, $enabled->getRouteCollector()->getCacheFile());
    Assert::same(204, $enabled->handle($request)->getStatusCode());
    $pluginRequest = (new ServerRequestFactory())->createServerRequest('GET', '/api/plugins/example');
    Assert::same(201, $enabled->handle($pluginRequest)->getStatusCode());

    $plugins->setValue(null, []);
    $disabled = createApp('/api');
    Assert::same($file, $disabled->getRouteCollector()->getCacheFile());
    Assert::exception(fn (): ResponseInterface => $disabled->handle($pluginRequest), \Slim\Exception\HttpNotFoundException::class);

    Assert::notSame($file, createApp('/churchcrm/api')->getRouteCollector()->getCacheFile());
    Assert::notSame($file, createApp('/api', true)->getRouteCollector()->getCacheFile());
    $version->setValue(null, '2.0.0');
    Assert::notSame($file, createApp('/api')->getRouteCollector()->getCacheFile());

    SystemURLs::init('', [], $file);
    $uncached = createApp('/api');
    Assert::null($uncached->getRouteCollector()->getCacheFile());
    Assert::same(204, $uncached->handle($request)->getStatusCode());
} finally {
    foreach (glob($root . '/Include/cache/routes/*') as $file) {
        unlink($file);
    }
    rmdir($root . '/Include/cache/routes');
    rmdir($root . '/Include/cache');
    rmdir($root . '/Include');
    rmdir($root);
}
