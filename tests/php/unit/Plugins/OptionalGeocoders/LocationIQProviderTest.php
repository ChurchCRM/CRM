<?php

declare(strict_types=1);

use ChurchCRM\dto\ConfigItem;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Plugin\Hook\HookManager;
use ChurchCRM\Plugin\Hooks;
use ChurchCRM\Plugins\OptionalGeocoders\LocationIQProvider;
use ChurchCRM\Plugins\OptionalGeocoders\OptionalGeocodersPlugin;
use ChurchCRM\Service\Geocoding\GeocodeOutcome;
use ChurchCRM\Service\Geocoding\GeocoderChain;
use ChurchCRM\Service\Geocoding\GeocoderHttpResponse;
use ChurchCRM\Service\Geocoding\GeocoderProviderInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Tester\Assert;

require dirname(__DIR__, 3) . '/bootstrap.php';
require APP_ROOT . '/plugins/core/optional-geocoders/src/LocationIQProvider.php';
require APP_ROOT . '/plugins/core/optional-geocoders/src/OptionalGeocodersPlugin.php';

/** Captures log entries so tests can verify API keys are never logged. */
final class CapturingLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $messages = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->messages[] = (string) $message . ' ' . json_encode($context);
    }
}

/** Stubbed LocationIQ provider that records outbound URLs without network access. */
final class FakeLocationIQProvider extends LocationIQProvider
{
    /** @var list<string> */
    public array $requests = [];

    /** @var list<string[]> */
    public array $requestHeaders = [];

    public function __construct(
        private readonly GeocoderHttpResponse $cannedResponse,
        string $apiKey = 'pk.test-secret-key-12345',
        ?CapturingLogger $logger = null
    ) {
        parent::__construct($apiKey);
        $this->logger = $logger ?? new NullLogger();
    }

    protected function fetchJson(string $url, array $headers = [], int $timeoutSeconds = 10): GeocoderHttpResponse
    {
        $this->requests[] = $url;
        $this->requestHeaders[] = $headers;

        return $this->cannedResponse;
    }
}

/** Minimal provider used to test GeocoderChain fallback behavior. */
final class StubFallbackProvider implements GeocoderProviderInterface
{
    public int $calls = 0;

    public function __construct(private readonly GeocodeOutcome $outcome)
    {
    }

    public function getName(): string
    {
        return 'Nominatim';
    }

    public function supports(?string $country): bool
    {
        return true;
    }

    public function geocode(string $street, ?string $city, ?string $state, ?string $zip, ?string $country, int $timeoutSeconds = 10): GeocodeOutcome
    {
        $this->calls++;

        return $this->outcome;
    }
}

$secretKey = 'pk.super-secret-locationiq-key-98765';
$successResponse = new GeocoderHttpResponse(200, [
    [
        'lat' => '40.7484405',
        'lon' => '-73.9856644',
        'address' => [
            'house_number' => '350',
            'road' => '5th Avenue',
            'city' => 'New York',
            'state' => 'New York',
            'ISO3166-2-lvl4' => 'US-NY',
            'postcode' => '10118',
            'country' => 'United States',
            'country_code' => 'us',
        ],
    ],
]);

// 1. Provider name and worldwide eligibility when key is configured
$provider = new FakeLocationIQProvider($successResponse, $secretKey);
Assert::same('LocationIQ', $provider->getName());
foreach (['US', 'GB', 'IN', 'NL', null, ''] as $country) {
    Assert::true($provider->supports($country), 'LocationIQ should support worldwide lookups when configured');
}

// 2. Empty API key skips provider completely without outbound HTTP requests
$emptyKey = new FakeLocationIQProvider($successResponse, '   ');
Assert::false($emptyKey->supports('US'));
Assert::same(GeocodeOutcome::NOT_FOUND, $emptyKey->geocode('350 5th Ave', 'New York', 'NY', '10118', 'US')->status);
Assert::same([], $emptyKey->requests, 'Empty API key must not make an HTTP request');

// 3. Successful 200 lookup parses coordinates and Nominatim-compatible address fields
$outcome = $provider->geocode('350 5th Ave', 'New York', 'NY', '10118', 'US');
Assert::true($outcome->isFound());
Assert::same(40.7484405, $outcome->result?->latitude);
Assert::same(-73.9856644, $outcome->result?->longitude);
Assert::same('LocationIQ', $outcome->result?->provider);
Assert::same('350 5th Avenue', $outcome->result?->address['street'] ?? null);
Assert::same('350', $outcome->result?->address['houseNumber'] ?? null);
Assert::same('New York', $outcome->result?->address['city'] ?? null);
Assert::same('NY', $outcome->result?->address['stateCode'] ?? null);
Assert::same('10118', $outcome->result?->address['zip'] ?? null);
Assert::same('United States', $outcome->result?->address['country'] ?? null);
Assert::same('US', $outcome->result?->address['countryCode'] ?? null);
Assert::same(1, \count($provider->requests));
Assert::contains('https://us1.locationiq.com/v1/search?', $provider->requests[0]);
Assert::contains('key=' . rawurlencode($secretKey), $provider->requests[0]);
Assert::contains('format=json', $provider->requests[0]);
Assert::contains('limit=1', $provider->requests[0]);

// 4. Blank address skips HTTP request
$blankAddress = new FakeLocationIQProvider($successResponse, $secretKey);
Assert::same(GeocodeOutcome::NOT_FOUND, $blankAddress->geocode('   ', '', null, '', null)->status);
Assert::same([], $blankAddress->requests);

// 5. Empty array or missing coordinates returns notFound
$emptyResults = new FakeLocationIQProvider(new GeocoderHttpResponse(200, []), $secretKey);
Assert::same(GeocodeOutcome::NOT_FOUND, $emptyResults->geocode('Nowhere', 'Nowhere', '', '', 'US')->status);

$missingCoords = new FakeLocationIQProvider(new GeocoderHttpResponse(200, [['display_name' => 'No coords']]), $secretKey);
Assert::same(GeocodeOutcome::NOT_FOUND, $missingCoords->geocode('350 5th Ave', 'New York', 'NY', '10118', 'US')->status);

// 6. 401/403 return unavailable (non-definitive so addresses stay retryable) AND never log the API key; 404 returns notFound
$authLogger = new CapturingLogger();
$unauthorized = new FakeLocationIQProvider(new GeocoderHttpResponse(401, null), $secretKey, $authLogger);
Assert::true($unauthorized->geocode('350 5th Ave', 'New York', 'NY', '10118', 'US')->isUnavailable());
Assert::true(\count($authLogger->messages) > 0, 'Expected a warning log on HTTP 401');
foreach ($authLogger->messages as $entry) {
    Assert::notContains($secretKey, $entry, 'API key must never appear in logs');
}

$forbiddenLogger = new CapturingLogger();
$forbidden = new FakeLocationIQProvider(new GeocoderHttpResponse(403, null), $secretKey, $forbiddenLogger);
Assert::true($forbidden->geocode('350 5th Ave', 'New York', 'NY', '10118', 'US')->isUnavailable());
foreach ($forbiddenLogger->messages as $entry) {
    Assert::notContains($secretKey, $entry, 'API key must never appear in logs');
}

// Rejected key in GeocoderChain still falls back to later providers
$rejectedFallback = new StubFallbackProvider(GeocodeOutcome::notFound());
$rejectedChain = new GeocoderChain([$unauthorized, $rejectedFallback], new NullLogger());
Assert::true($rejectedChain->lookup('350 5th Ave', 'New York', 'NY', '10118', 'US')->isUnavailable());
Assert::same(1, $rejectedFallback->calls);

$notFound = new FakeLocationIQProvider(new GeocoderHttpResponse(404, null), $secretKey);
Assert::same(GeocodeOutcome::NOT_FOUND, $notFound->geocode('350 5th Ave', 'New York', 'NY', '10118', 'US')->status);

// 7. 429 / 5xx / transport error return unavailable
$rateLimited = new FakeLocationIQProvider(new GeocoderHttpResponse(429, null, 20), $secretKey);
$limitedOutcome = $rateLimited->geocode('350 5th Ave', 'New York', 'NY', '10118', 'US');
Assert::true($limitedOutcome->isUnavailable());
Assert::same(20, $limitedOutcome->retryAfterSeconds);

$serverError = new FakeLocationIQProvider(new GeocoderHttpResponse(503, null), $secretKey);
Assert::true($serverError->geocode('350 5th Ave', 'New York', 'NY', '10118', 'US')->isUnavailable());

$transportError = new FakeLocationIQProvider(new GeocoderHttpResponse(0, null), $secretKey);
Assert::true($transportError->geocode('350 5th Ave', 'New York', 'NY', '10118', 'US')->isUnavailable());

// 8. The enabled plugin registers LocationIQ only when it has a key.
$names = static fn (string $ranking): array => array_map(
    static fn (GeocoderProviderInterface $provider): string => $provider->getName(),
    GeocoderChain::resolveProviders($ranking),
);
$ranking = 'LocationIQ, Nominatim';
$keyName = 'plugin.optional-geocoders.locationIqApiKey';
$config = new ReflectionProperty(SystemConfig::class, 'configs');
$setConfig = static function (string $key) use ($config, $keyName, $ranking): void {
    $config->setValue(null, [
        GeocoderChain::CONFIG_KEY => new ConfigItem(GeocoderChain::CONFIG_KEY, 'choice', $ranking),
        $keyName => new ConfigItem($keyName, 'password', $key),
    ]);
};
$plugin = new OptionalGeocodersPlugin();
$plugin->boot();
$setConfig('  ');
Assert::same(['Nominatim'], $names($ranking));
$setConfig($secretKey);
Assert::same(['LocationIQ', 'Nominatim'], $names($ranking));
Assert::contains('href="https://locationiq.com"', $plugin->getFooterContent());
Assert::contains('href="https://www.openstreetmap.org/copyright"', $plugin->getFooterContent());

HookManager::removeFilter(Hooks::GEOCODERS_REGISTER, [$plugin, 'registerProviders']);
Assert::same(['Nominatim'], $names($ranking));
Assert::same(['Nominatim'], $names('LocationIQ'));

$unconfiguredLocationIQ = new FakeLocationIQProvider($successResponse, '');
$nominatimFallback = new StubFallbackProvider(GeocodeOutcome::notFound());
$chain = new GeocoderChain([$unconfiguredLocationIQ, $nominatimFallback], new NullLogger());
Assert::same(GeocodeOutcome::NOT_FOUND, $chain->lookup('350 5th Ave', 'New York', 'NY', '10118', 'US')->status);
Assert::same([], $unconfiguredLocationIQ->requests);
Assert::same(1, $nominatimFallback->calls);
