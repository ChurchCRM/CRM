<?php

namespace ChurchCRM\Slim;

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Plugin\PluginManager;
use ChurchCRM\Utils\VersionUtils;
use Slim\App;
use FastRoute\DataGenerator\GroupCountBased;
use FastRoute\RouteCollector;
use FastRoute\RouteParser\Std;

class RouteCache
{
    /** Configure after all routes (including plugin routes) have been registered. */
    public static function configure(App $app): void
    {
        $directory = SystemURLs::getDocumentRoot() . '/Include/cache/routes';
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            return;
        }

        $collector = $app->getRouteCollector();
        // FastRoute stores Slim's route identifiers, so registration order matters.
        // Include the actual routes to handle plugin updates and conditional registration.
        $routes = [];
        foreach ($collector->getRoutes() as $route) {
            $routes[] = [$route->getIdentifier(), $route->getMethods(), $route->getPattern()];
        }
        $key = hash('sha256', serialize([
            VersionUtils::getInstalledVersion(),
            $collector->getBasePath(),
            array_keys(PluginManager::getActivePlugins()),
            $routes,
        ]));
        $file = $directory . '/' . $key . '.php';

        if (!is_file($file) && is_writable($directory)) {
            // Match Slim's dispatcher format and publish atomically, so concurrent
            // requests never load a partially written PHP file.
            $fastRoutes = new RouteCollector(new Std(), new GroupCountBased());
            foreach ($routes as [$identifier, $methods, $pattern]) {
                $fastRoutes->addRoute($methods, $collector->getBasePath() . $pattern, $identifier);
            }
            $contents = '<?php return ' . var_export($fastRoutes->getData(), true) . ';';
            $temporary = @tempnam($directory, 'routes-');
            if ($temporary !== false) {
                if (@file_put_contents($temporary, $contents) !== strlen($contents) || !@rename($temporary, $file)) {
                    @unlink($temporary);
                }
            }
        }

        if (is_file($file) && is_readable($file)) {
            $collector->setCacheFile($file);
        }
    }
}
