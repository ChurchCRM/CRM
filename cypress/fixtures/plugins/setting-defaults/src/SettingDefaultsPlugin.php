<?php

namespace ChurchCRM\Plugins\SettingDefaults;

use ChurchCRM\Plugin\AbstractPlugin;

class SettingDefaultsPlugin extends AbstractPlugin
{
    public function getId(): string
    {
        return 'setting-defaults';
    }

    public function getName(): string
    {
        return 'Setting Defaults';
    }

    public function getDescription(): string
    {
        return 'Cypress fixture plugin.';
    }

    public function boot(): void
    {
    }

    public function getStoredValues(): array
    {
        $values = [];
        foreach (['greeting', 'speed', 'acceptGifts', 'apiKey'] as $key) {
            $values[$key] = $this->getConfigValue($key);
        }

        return $values;
    }
}
