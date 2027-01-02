<?php

namespace ChurchCRM\Plugins\OptionalGeocoders;

use ChurchCRM\Plugin\AbstractPlugin;
use ChurchCRM\Plugin\Hook\HookManager;
use ChurchCRM\Plugin\Hooks;
use ChurchCRM\Service\Geocoding\GeocoderChain;
use ChurchCRM\Service\Geocoding\GeocoderProviderInterface;
use ChurchCRM\Utils\InputUtils;

final class OptionalGeocodersPlugin extends AbstractPlugin
{
    public function getId(): string
    {
        return 'optional-geocoders';
    }

    public function getName(): string
    {
        return 'Optional Geocoding Services';
    }

    public function getDescription(): string
    {
        return 'Adds optional services for locating street addresses.';
    }

    public function boot(): void
    {
        HookManager::addFilter(Hooks::GEOCODERS_REGISTER, [$this, 'registerProviders']);
    }

    /**
     * @param GeocoderProviderInterface[] $providers
     * @return GeocoderProviderInterface[]
     */
    public function registerProviders(array $providers): array
    {
        $apiKey = trim((string) $this->getConfigValue('locationIqApiKey'));
        if ($apiKey !== '') {
            $providers[] = new LocationIQProvider($apiKey);
        }

        return $providers;
    }

    public function getFooterContent(): string
    {
        foreach (GeocoderChain::fromConfig()->getProviders() as $provider) {
            if ($provider instanceof LocationIQProvider) {
                return '<div id="locationiq-attribution" class="container-xl text-center text-secondary small pb-3">'
                    . '<a href="https://locationiq.com">' . InputUtils::escapeHTML(gettext('Search by LocationIQ.com')) . '</a>'
                    . ' (<a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>)</div>';
            }
        }

        return '';
    }
}
