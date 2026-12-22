<?php

declare(strict_types=1);

use ChurchCRM\Service\Geocoding\GeocodeOutcome;
use ChurchCRM\Service\Geocoding\GeocoderChain;
use ChurchCRM\Service\Geocoding\GeocoderProviderInterface;
use ChurchCRM\Service\Geocoding\GeocodeResult;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use Tester\Assert;

require dirname(__DIR__, 3) . '/bootstrap.php';

/** A provider that always gives the same answer and counts how often it is asked. */
final class StandInProvider implements GeocoderProviderInterface
{
    public int $calls = 0;

    public function __construct(private readonly string $name, private readonly GeocodeOutcome $answer)
    {
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function supports(?string $country): bool
    {
        return true;
    }

    public function geocode(string $street, ?string $city, ?string $state, ?string $zip, ?string $country, int $timeoutSeconds = 10): GeocodeOutcome
    {
        $this->calls++;

        return $this->answer;
    }
}

/** A logger that remembers the level of every message above debug. */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $levels = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        if ($level !== LogLevel::DEBUG) {
            $this->levels[] = (string) $level;
        }
    }
}

/** The chain with no waiting between retries and a clock the test moves. */
final class TestGeocoderChain extends GeocoderChain
{
    public static float $clock = 1000.0;

    protected function pause(float $seconds): void
    {
    }

    protected function now(): float
    {
        return self::$clock;
    }
}

$found = GeocodeOutcome::found(new GeocodeResult(40.7484, -73.9857, 'Up'));
$lookup = static fn (GeocoderChain $chain): GeocodeOutcome => $chain->lookup('350 5th Avenue', 'New York', 'NY', '10118', 'US');
$attempts = GeocoderChain::MAX_RETRIES + 1;

$down = new StandInProvider('Down', GeocodeOutcome::unavailable());
$chain = new TestGeocoderChain([$down], new NullLogger());
Assert::true($lookup($chain)->isUnavailable());
Assert::same($attempts, $down->calls, 'Unavailable provider is retried');
Assert::true($lookup($chain)->isUnavailable());
Assert::same($attempts, $down->calls, 'Next address reuses the unavailable result');
TestGeocoderChain::$clock += GeocoderChain::REST_SECONDS + 1;
$lookup($chain);
Assert::same(2 * $attempts, $down->calls, 'Provider is retried after resting');

$limited = new StandInProvider('Limited', GeocodeOutcome::unavailable(300));
$chain = new TestGeocoderChain([$limited], new NullLogger());
$lookup($chain);
$asked = $limited->calls;
Assert::true($asked > 0);
TestGeocoderChain::$clock += GeocoderChain::REST_SECONDS + 1;
$lookup($chain);
Assert::same($asked, $limited->calls, 'Longer Retry-After controls the rest');
TestGeocoderChain::$clock += 300;
$lookup($chain);
Assert::true($limited->calls > $asked, 'Provider is retried after Retry-After');

$first = new StandInProvider('FirstDown', GeocodeOutcome::unavailable());
$up = new StandInProvider('Up', $found);
$chain = new TestGeocoderChain([$first, $up], new NullLogger());
$lookup($chain);
$outcome = $lookup($chain);
Assert::true($outcome->isFound());
Assert::same($attempts, $first->calls, 'Resting provider is skipped');
Assert::same(2, $up->calls, 'Available provider is asked for every address');

$missing = new StandInProvider('Missing', GeocodeOutcome::notFound());
$logger = new RecordingLogger();
$outcome = $lookup(new TestGeocoderChain([$missing], $logger));
Assert::false($outcome->isFound() || $outcome->isUnavailable(), 'Unresolvable address stays a not-found outcome');
Assert::same([LogLevel::INFO], $logger->levels, 'Not-found is an expected outcome, logged at info');

$logger = new RecordingLogger();
$outcome = $lookup(new TestGeocoderChain([new StandInProvider('Down', GeocodeOutcome::unavailable())], $logger));
Assert::true($outcome->isUnavailable());
Assert::same(LogLevel::WARNING, end($logger->levels), 'No provider could answer stays a warning');

// A blank ranking turns geocoding off (#14031): no providers, and a lookup
// asks none of them, so it answers not-found without a network call. The test
// seed relies on this to keep CI off the live geocoders.
Assert::same([], GeocoderChain::resolveProviders(''), 'Blank ranking resolves to no providers');
Assert::same([], GeocoderChain::resolveProviders('  '), 'Whitespace-only ranking resolves to no providers');
$outcome = $lookup(new TestGeocoderChain([], new NullLogger()));
Assert::false($outcome->isFound() || $outcome->isUnavailable(), 'No providers is a not-found outcome');

// A ranking that names no known provider still falls back to Nominatim.
Assert::same(1, count(GeocoderChain::resolveProviders('Nowhere')), 'Unknown-only ranking falls back to one provider');
Assert::same('Nominatim', GeocoderChain::resolveProviders('Nowhere')[0]->getName(), 'The fallback provider is Nominatim');
