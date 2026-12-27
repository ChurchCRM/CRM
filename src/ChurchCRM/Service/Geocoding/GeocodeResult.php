<?php

namespace ChurchCRM\Service\Geocoding;

/**
 * One provider's answer: coordinates plus the address the provider matched.
 * The matched address lets a caller compare it with what is stored.
 */
final readonly class GeocodeResult
{
    /**
     * @param array{street?: string, houseNumber?: string, city?: string, state?: string, stateCode?: string, zip?: string, country?: string, countryCode?: string} $address
     */
    public function __construct(
        public float $latitude,
        public float $longitude,
        public string $provider,
        public array $address = [],
    ) {
    }

    public function hasCoordinates(): bool
    {
        return $this->latitude !== 0.0 || $this->longitude !== 0.0;
    }

    /**
     * @return array{Latitude: float, Longitude: float}
     */
    public function toLatLong(): array
    {
        return ['Latitude' => $this->latitude, 'Longitude' => $this->longitude];
    }
}
