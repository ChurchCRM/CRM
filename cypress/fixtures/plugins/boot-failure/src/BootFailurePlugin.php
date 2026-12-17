<?php

namespace ChurchCRM\Plugins\BootFailure;

use ChurchCRM\Plugin\AbstractPlugin;

class BootFailurePlugin extends AbstractPlugin
{
    public function getId(): string
    {
        return 'boot-failure';
    }

    public function getName(): string
    {
        return 'Boot Failure';
    }

    public function getDescription(): string
    {
        return 'Cypress fixture plugin.';
    }

    // Boots cleanly at 1.x so it can be enabled; an upgrade to 2.x makes every later load throw.
    public function boot(): void
    {
        $manifest = json_decode((string) file_get_contents($this->basePath . '/plugin.json'), true);
        if (version_compare((string) ($manifest['version'] ?? '0'), '2.0.0', '>=')) {
            throw new \RuntimeException('boot-failure fixture throws from 2.0.0');
        }
    }
}
