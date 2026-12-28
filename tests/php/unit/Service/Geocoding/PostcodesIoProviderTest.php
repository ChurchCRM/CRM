<?php

declare(strict_types=1);

use ChurchCRM\Service\Geocoding\GeocodeOutcome;
use ChurchCRM\Service\Geocoding\GeocoderChain;
use ChurchCRM\Service\Geocoding\GeocoderHttpResponse;
use ChurchCRM\Service\Geocoding\GeocoderProviderInterface;
use ChurchCRM\Service\Geocoding\PostcodesIoProvider;
use Psr\Log\NullLogger;
use Tester\Assert;

require dirname(__DIR__, 3) . '/bootstrap.php';

/** Stubbed Postcodes.io provider that records outbound URLs without network access. */
final class FakePostcodesIoProvider extends PostcodesIoProvider
{
    /** @var list<string> */
    public array $requests = [];

    public function __construct(private readonly GeocoderHttpResponse $cannedResponse)
    {
        $this->logger = new NullLogger();
    }

    protected function fetchJson(string $url, array $headers = [], int $timeoutSeconds = 10): GeocoderHttpResponse
    {
        $this->requests[] = $url;

        return $this->cannedResponse;
    }
}

/** Minimal provider used to test GeocoderChain fallback behavior. */
final class StubNominatimProvider implements GeocoderProviderInterface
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

$successResponse = new GeocoderHttpResponse(200, [
    'status' => 200,
    'result' => [
        'postcode' => 'SW1A 1AA',
        'longitude' => -0.141588,
        'latitude' => 51.501009,
        'country' => 'England',
        'admin_district' => 'Westminster',
        'region' => 'London',
    ],
]);

// 1. Country eligibility
$provider = new FakePostcodesIoProvider($successResponse);
Assert::same('Postcodes.io', $provider->getName());
foreach (['GB', 'gb', 'UK', 'uk', 'GBR', 'United Kingdom', 'united kingdom', 'England', 'Scotland', 'Wales', 'Northern Ireland'] as $ukLabel) {
    Assert::true($provider->supports($ukLabel), "Expected supports('$ukLabel') to be true");
}
foreach (['US', 'USA', 'IN', 'DE', '', '   ', null] as $nonUkLabel) {
    Assert::false($provider->supports($nonUkLabel), 'Expected non-UK/blank country to be declined');
}

// 2. Valid UK postcode lookup (200 OK)
$outcome = $provider->geocode('Buckingham Palace', 'London', '', 'SW1A 1AA', 'GB');
Assert::true($outcome->isFound());
Assert::same(51.501009, $outcome->result?->latitude);
Assert::same(-0.141588, $outcome->result?->longitude);
Assert::same('Postcodes.io', $outcome->result?->provider);
Assert::same('SW1A 1AA', $outcome->result?->address['zip'] ?? null);
Assert::same('Westminster', $outcome->result?->address['city'] ?? null);
Assert::same('London', $outcome->result?->address['state'] ?? null);
Assert::same('United Kingdom', $outcome->result?->address['country'] ?? null);
Assert::same('GB', $outcome->result?->address['countryCode'] ?? null);
Assert::same(['https://api.postcodes.io/postcodes/SW1A1AA'], $provider->requests);

// 3. Lowercase and extra spaces normalization
$normalized = new FakePostcodesIoProvider($successResponse);
$outcome = $normalized->geocode('', 'London', '', '  sw1a   1aa  ', 'UK');
Assert::true($outcome->isFound());
Assert::same(['https://api.postcodes.io/postcodes/SW1A1AA'], $normalized->requests);

// 4. Postcode extracted from street when zip is missing
$fromStreet = new FakePostcodesIoProvider($successResponse);
$outcome = $fromStreet->geocode('10 Downing Street, London SW1A 2AA', 'London', '', null, 'United Kingdom');
Assert::true($outcome->isFound());
Assert::same(['https://api.postcodes.io/postcodes/SW1A2AA'], $fromStreet->requests);

// 5. Missing or invalid postcode skips HTTP request
$invalid = new FakePostcodesIoProvider($successResponse);
Assert::same(GeocodeOutcome::NOT_FOUND, $invalid->geocode('123 High Street', 'London', '', '', 'GB')->status);
Assert::same(GeocodeOutcome::NOT_FOUND, $invalid->geocode('123 High Street', 'London', '', 'NOT-A-POSTCODE', 'GB')->status);
Assert::same(GeocodeOutcome::NOT_FOUND, $invalid->geocode('350 5th Avenue', 'New York', 'NY', '10118', 'GB')->status);
Assert::same([], $invalid->requests, 'Invalid or missing postcodes must not make an HTTP request');

// 6. 404 "Postcode not found" returns notFound (not unavailable)
$notFound = new FakePostcodesIoProvider(new GeocoderHttpResponse(404, null));
$outcome = $notFound->geocode('Nowhere', 'London', '', 'ZZ99 9ZZ', 'GB');
Assert::same(GeocodeOutcome::NOT_FOUND, $outcome->status);
Assert::same(['https://api.postcodes.io/postcodes/ZZ999ZZ'], $notFound->requests);

// 7. Malformed 200 payload (missing coordinates or non-200 JSON status) returns notFound
$badPayload = new FakePostcodesIoProvider(new GeocoderHttpResponse(200, ['status' => 404, 'error' => 'Postcode not found']));
Assert::same(GeocodeOutcome::NOT_FOUND, $badPayload->geocode('', '', '', 'SW1A 1AA', 'GB')->status);

$missingCoords = new FakePostcodesIoProvider(new GeocoderHttpResponse(200, ['status' => 200, 'result' => ['postcode' => 'SW1A 1AA']]));
Assert::same(GeocodeOutcome::NOT_FOUND, $missingCoords->geocode('', '', '', 'SW1A 1AA', 'GB')->status);

// 8. Network error / 429 / 5xx returns unavailable
$networkError = new FakePostcodesIoProvider(new GeocoderHttpResponse(0, null));
Assert::true($networkError->geocode('', '', '', 'SW1A 1AA', 'GB')->isUnavailable());

$rateLimited = new FakePostcodesIoProvider(new GeocoderHttpResponse(429, null, 30));
$limitedOutcome = $rateLimited->geocode('', '', '', 'SW1A 1AA', 'GB');
Assert::true($limitedOutcome->isUnavailable());
Assert::same(30, $limitedOutcome->retryAfterSeconds);

$serverError = new FakePostcodesIoProvider(new GeocoderHttpResponse(503, null));
Assert::true($serverError->geocode('', '', '', 'SW1A 1AA', 'GB')->isUnavailable());

// 9. GeocoderChain registration and UK fallback
$resolved = GeocoderChain::resolveProviders('Nominatim, Postcodes.io');
Assert::same(['Nominatim', 'Postcodes.io'], array_map(static fn (GeocoderProviderInterface $p): string => $p->getName(), $resolved));
Assert::true(\in_array('Postcodes.io', GeocoderChain::availableProviderNames(), true));

$nominatimMiss = new StubNominatimProvider(GeocodeOutcome::notFound());
$postcodesHit = new FakePostcodesIoProvider($successResponse);
$chain = new GeocoderChain([$nominatimMiss, $postcodesHit], new NullLogger());
$chainOutcome = $chain->lookup('Buckingham Palace', 'London', '', 'SW1A 1AA', 'GB');
Assert::true($chainOutcome->isFound());
Assert::same('Postcodes.io', $chainOutcome->result?->provider);
Assert::same(1, $nominatimMiss->calls);
Assert::same(1, \count($postcodesHit->requests));

// US address skips Postcodes.io in the chain
$usPostcodes = new FakePostcodesIoProvider($successResponse);
$usChain = new GeocoderChain([$usPostcodes], new NullLogger());
Assert::same(GeocodeOutcome::NOT_FOUND, $usChain->lookup('350 5th Ave', 'New York', 'NY', '10118', 'US')->status);
Assert::same([], $usPostcodes->requests);
