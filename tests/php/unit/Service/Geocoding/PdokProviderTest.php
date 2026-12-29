<?php

declare(strict_types=1);

use ChurchCRM\Service\Geocoding\GeocodeOutcome;
use ChurchCRM\Service\Geocoding\GeocoderChain;
use ChurchCRM\Service\Geocoding\GeocoderHttpResponse;
use ChurchCRM\Service\Geocoding\GeocodeResult;
use ChurchCRM\Service\Geocoding\NominatimGeocoder;
use ChurchCRM\Service\Geocoding\PdokProvider;
use Psr\Log\NullLogger;
use Tester\Assert;

require dirname(__DIR__, 3) . '/bootstrap.php';

$providers = GeocoderChain::resolveProviders('PDOK, Nominatim');
Assert::type(PdokProvider::class, $providers[0]);
Assert::type(NominatimGeocoder::class, $providers[1]);

$pdok = new class extends PdokProvider {
    public GeocoderHttpResponse $response;
    public string $url = '';
    public int $timeout = 0;
    public int $calls = 0;

    protected function fetchJson(string $url, array $headers = [], int $timeoutSeconds = 10): GeocoderHttpResponse
    {
        $this->calls++;
        $this->url = $url;
        $this->timeout = $timeoutSeconds;

        return $this->response;
    }
};

foreach (['NL', 'NLD', 'Nederland', 'Netherlands', 'Netherlands (Nederland)', ' nl '] as $country) {
    Assert::true($pdok->supports($country));
}
foreach ([null, '', 'BE', 'Caribbean Netherlands'] as $country) {
    Assert::false($pdok->supports($country));
}

$match = ['centroide_ll' => 'POINT(4.89260292 52.37316635)'];
$pdok->response = new GeocoderHttpResponse(200, ['response' => ['numFound' => 1, 'docs' => [$match]]]);
$lookup = static fn (): GeocodeOutcome => $pdok->geocode('Dam 1', 'Amsterdam', 'Noord-Holland', '1012JS', 'NL', 4);
$result = $lookup()->result;
[$endpoint, $query] = explode('?', $pdok->url);
Assert::same('https://api.pdok.nl/bzk/locatieserver/search/v3_1/free', $endpoint);
parse_str($query, $params);
Assert::same('"Dam" AND "1" AND "1012JS" AND "Amsterdam"', $params['q']);
Assert::same('type:adres', $params['fq']);
Assert::same('1', $params['rows']);
Assert::same(4, $pdok->timeout);
Assert::same('PDOK', $result->provider);
Assert::same(52.37316635, $result->latitude);
Assert::same(4.89260292, $result->longitude);
Assert::same(GeocodeOutcome::NOT_FOUND, $pdok->geocode('', null, null, null, 'NL')->status);

$fallback = new class extends NominatimGeocoder {
    public function geocode(string $street, ?string $city, ?string $state, ?string $zip, ?string $country, int $timeoutSeconds = 10): GeocodeOutcome
    {
        return GeocodeOutcome::found(new GeocodeResult(52.37, 4.89, self::NAME));
    }
};
$chain = new GeocoderChain([$pdok, $fallback], new NullLogger());
$providerFor = static fn (string $country): string => $chain->lookup('Dam 1', 'Amsterdam', null, null, $country)->result->provider;
Assert::same('Nominatim', $providerFor('BE'));
Assert::same(1, $pdok->calls);
Assert::same('PDOK', $providerFor('NL'));

foreach ([
    ['numFound' => 0, 'docs' => [$match]],
    ['numFound' => 2, 'docs' => [$match]],
    ['numFound' => 1, 'docs' => []],
    ['numFound' => 1, 'docs' => [[]]],
    ['numFound' => 1, 'docs' => [['centroide_ll' => 'POINT(4.89, 52.37)']]],
    ['numFound' => 1, 'docs' => [['centroide_ll' => 'POINT(121394 487383)']]],
] as $response) {
    $pdok->response = new GeocoderHttpResponse(200, ['response' => $response]);
    Assert::same(GeocodeOutcome::NOT_FOUND, $lookup()->status);
    Assert::same('Nominatim', $providerFor('NL'));
}

$pdok->response = new GeocoderHttpResponse(400, null);
Assert::same('Nominatim', $providerFor('NL'));
$pdok->response = new GeocoderHttpResponse(503, null, 60);
Assert::true($lookup()->isUnavailable());
Assert::same(60, $lookup()->retryAfterSeconds);
Assert::same('Nominatim', $providerFor('NL'));
