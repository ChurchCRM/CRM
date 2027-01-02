<?php

namespace ChurchCRM\Service\Geocoding;

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Plugin\Hook\HookManager;
use ChurchCRM\Plugin\Hooks;
use ChurchCRM\Plugin\PluginManager;
use ChurchCRM\Utils\AddressDefaults;
use ChurchCRM\Utils\LoggerUtils;
use Generator;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Asks the configured geocoding providers one by one. The order comes from the
 * `sGeocoderProviders` setting, a comma-separated list such as "Nominatim, US Census"
 * (just "Nominatim" by default; US Census is opt-in). Unknown names are logged and
 * ignored; a list that names no known provider falls back to Nominatim. A blank
 * setting turns geocoding off: no provider is asked and every lookup answers
 * "unavailable", so stored coordinates are kept.
 *
 * results() is lazy: a provider is only called when the caller asks for the next
 * result, so stopping at the first usable one never contacts the rest.
 *
 * A provider that is unavailable (timeout, 429, 5xx) is retried with backoff inside
 * TIME_BUDGET_SECONDS, then the next provider is tried. A provider still unavailable
 * after its retries rests for REST_SECONDS (or its Retry-After, when longer): it
 * answers "unavailable" at once, so a request that geocodes many addresses waits
 * for it only once. lookup() tells "not found" from "unavailable".
 */
class GeocoderChain
{
    public const CONFIG_KEY = 'sGeocoderProviders';

    /** No further provider is started after this many seconds, which keeps a family save under PHP's 30 s limit. */
    public const TIME_BUDGET_SECONDS = 18;

    /** Extra attempts after a provider reports unavailable. */
    public const MAX_RETRIES = 2;

    /** How long a provider still unavailable after its retries is not asked again. */
    public const REST_SECONDS = 60;

    /** Longest a single request may take, before the remaining budget shortens it. */
    private const int REQUEST_TIMEOUT_SECONDS = 10;

    /** @var array<string, GeocoderProviderInterface[]> providers per ranking string, resolved once per request */
    private static array $resolved = [];

    /** @var array<string, float> provider name => time until which it rests */
    private static array $restingUntil = [];

    /** @var GeocoderProviderInterface[] */
    private readonly array $providers;

    private readonly LoggerInterface $logger;

    /**
     * @param GeocoderProviderInterface[] $providers in order of preference
     */
    public function __construct(array $providers, ?LoggerInterface $logger = null)
    {
        $this->providers = $providers;
        $this->logger = $logger ?? LoggerUtils::getAppLogger() ?? new NullLogger();
    }

    /**
     * Build the chain from the `sGeocoderProviders` setting.
     */
    public static function fromConfig(): self
    {
        $ranking = (string) SystemConfig::getValue(self::CONFIG_KEY);

        return new self(self::$resolved[$ranking] ??= self::resolveProviders($ranking));
    }

    /**
     * Built-in and configured plugin providers, keyed by lower-case name.
     *
     * @return array<string, GeocoderProviderInterface>
     */
    public static function availableProviders(): array
    {
        $builtIn = [new NominatimGeocoder(), new CensusGeocoder(), new PostcodesIoProvider()];
        $providers = $builtIn;
        try {
            // API and background requests may reach the chain before rendering a page header.
            if (SystemURLs::getDocumentRoot() !== null) {
                PluginManager::init(SystemURLs::getDocumentRoot() . '/plugins');
            }
            $providers = HookManager::applyFilters(Hooks::GEOCODERS_REGISTER, $builtIn);
        } catch (\Throwable $exception) {
            LoggerUtils::getAppLogger()?->warning('Geocoding: could not load plugin providers', ['exception' => $exception]);
        }

        $registered = [];
        foreach (array_merge($builtIn, is_array($providers) ? $providers : []) as $provider) {
            if ($provider instanceof GeocoderProviderInterface) {
                $registered[strtolower($provider->getName())] ??= $provider;
            }
        }

        return $registered;
    }

    /**
     * The country used to decide which providers apply: the record's own, else the
     * default country, else the church country. Null when all of them are blank.
     */
    public static function resolveCountry(?string $recordCountry): ?string
    {
        $recordCountry = trim((string) $recordCountry);
        if ($recordCountry !== '') {
            return $recordCountry;
        }

        return AddressDefaults::country() ?: null;
    }

    /**
     * Turn "Nominatim, US Census" into provider instances, in order.
     *
     * @return GeocoderProviderInterface[]
     */
    public static function resolveProviders(string $ranking): array
    {
        $logger = LoggerUtils::getAppLogger() ?? new NullLogger();
        if (trim($ranking) === '') {
            $logger->info('Geocoding: ' . self::CONFIG_KEY . ' is blank, geocoding is off');

            return [];
        }

        $available = self::availableProviders();
        $providers = [];

        foreach (explode(',', $ranking) as $name) {
            $key = strtolower(trim($name));
            if ($key === '' || isset($providers[$key])) {
                continue;
            }
            if (!isset($available[$key])) {
                $logger->warning('Geocoding: unknown provider ignored', ['provider' => trim($name)]);
                continue;
            }
            $providers[$key] = $available[$key];
        }

        if ($providers === []) {
            $logger->warning('Geocoding: no usable provider is configured, falling back to Nominatim', ['setting' => self::CONFIG_KEY]);
            $providers[] = $available['nominatim'];
        }

        return array_values($providers);
    }

    /**
     * @return GeocoderProviderInterface[]
     */
    public function getProviders(): array
    {
        return $this->providers;
    }

    /**
     * One usable result per provider that found the address, in provider order.
     * Providers that do not cover the country, are unavailable, or find nothing are skipped.
     * $country is the record's own country; the country that decides which providers
     * apply is resolved from it (see resolveCountry()).
     *
     * @return Generator<int, GeocodeResult>
     */
    public function results(string $street, ?string $city, ?string $state, ?string $zip, ?string $country): Generator
    {
        foreach ($this->outcomes($street, $city, $state, $zip, $country) as $outcome) {
            if ($outcome->result !== null) {
                yield $outcome->result;
            }
        }
    }

    /**
     * The first provider's answer that found the address. Otherwise unavailable when
     * any provider that was asked could not answer (the address may resolve later) or
     * geocoding is off, else not found.
     */
    public function lookup(string $street, ?string $city, ?string $state, ?string $zip, ?string $country): GeocodeOutcome
    {
        if ($this->providers === []) {
            return GeocodeOutcome::unavailable();
        }

        $unavailable = false;
        foreach ($this->outcomes($street, $city, $state, $zip, $country) as $outcome) {
            if ($outcome->isFound()) {
                return $outcome;
            }
            $unavailable = $unavailable || $outcome->isUnavailable();
        }

        if ($unavailable) {
            $this->logger->warning('Geocoding: no provider could answer, the address may resolve later');

            return GeocodeOutcome::unavailable();
        }

        $this->logger->info('Geocoding: No results found for address from any provider (see service log for familyId)');

        return GeocodeOutcome::notFound();
    }

    /**
     * The first usable result, or null when no provider found the address.
     */
    public function geocode(string $street, ?string $city, ?string $state, ?string $zip, ?string $country): ?GeocodeResult
    {
        return $this->lookup($street, $city, $state, $zip, $country)->result;
    }

    /**
     * One outcome per provider asked, lazily, in provider order. A provider that is
     * unavailable is retried with jittered backoff while the time budget allows.
     *
     * @return Generator<int, GeocodeOutcome>
     */
    private function outcomes(string $street, ?string $city, ?string $state, ?string $zip, ?string $country): Generator
    {
        $resolvedCountry = self::resolveCountry($country);
        $startedAt = microtime(true);

        foreach ($this->providers as $provider) {
            if (microtime(true) - $startedAt >= static::TIME_BUDGET_SECONDS) {
                $this->logger->warning('Geocoding: time budget used up, not trying this or later providers', ['provider' => $provider->getName()]);
                return;
            }

            if (!$provider->supports($resolvedCountry)) {
                $this->logger->debug('Geocoding: ' . $provider->getName() . ' skipped, does not cover "' . $resolvedCountry . '"');
                continue;
            }

            if ((self::$restingUntil[$provider->getName()] ?? 0.0) > $this->now()) {
                $this->logger->debug('Geocoding: ' . $provider->getName() . ' skipped, resting after it was unavailable');
                yield GeocodeOutcome::unavailable();
                continue;
            }

            $outcome = $this->ask($provider, $startedAt, $street, $city, $state, $zip, $country);
            if ($outcome->isUnavailable()) {
                $restSeconds = max(static::REST_SECONDS, $outcome->retryAfterSeconds ?? 0);
                self::$restingUntil[$provider->getName()] = $this->now() + $restSeconds;
                $this->logger->warning('Geocoding: provider still unavailable, pausing it', ['provider' => $provider->getName(), 'restSeconds' => $restSeconds]);
            }
            if ($outcome->isFound()) {
                $result = $outcome->result;
                $this->logger->debug('Geocoding: ' . $provider->getName() . ' found lat=' . $result?->latitude . ', lng=' . $result?->longitude);
            } else {
                $this->logger->debug('Geocoding: ' . $provider->getName() . ' ' . ($outcome->isUnavailable() ? 'was unavailable' : 'had no result'));
            }

            yield $outcome;
        }
    }

    private function ask(GeocoderProviderInterface $provider, float $startedAt, string $street, ?string $city, ?string $state, ?string $zip, ?string $country): GeocodeOutcome
    {
        for ($attempt = 1; ; $attempt++) {
            $remaining = static::TIME_BUDGET_SECONDS - (microtime(true) - $startedAt);
            $this->logger->debug('Geocoding: trying ' . $provider->getName() . ' (attempt ' . $attempt . ')');

            try {
                $outcome = $provider->geocode($street, $city, $state, $zip, $country, max(1, min(self::REQUEST_TIMEOUT_SECONDS, (int) ceil($remaining))));
            } catch (\Throwable $exception) {
                $this->logger->warning('Geocoding: provider error', ['provider' => $provider->getName(), 'exception' => $exception]);

                return GeocodeOutcome::unavailable();
            }

            if (!$outcome->isUnavailable()) {
                return $outcome;
            }

            // Nominatim allows one request per second, so wait at least that long.
            $wait = max(1, $outcome->retryAfterSeconds ?? 0) + random_int(0, 500) / 1000;
            $elapsed = microtime(true) - $startedAt;
            $this->logger->warning(
                'Geocoding: provider unavailable',
                ['provider' => $provider->getName(), 'attempt' => $attempt, 'maxAttempts' => self::MAX_RETRIES + 1, 'retryAfterSeconds' => $outcome->retryAfterSeconds]
            );
            if ($attempt > self::MAX_RETRIES || $elapsed + $wait + 1 >= static::TIME_BUDGET_SECONDS) {
                return $outcome;
            }

            $this->pause($wait);
        }
    }

    protected function pause(float $seconds): void
    {
        usleep((int) ($seconds * 1_000_000));
    }

    protected function now(): float
    {
        return microtime(true);
    }
}
