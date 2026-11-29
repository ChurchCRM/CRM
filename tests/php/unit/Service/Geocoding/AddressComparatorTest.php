<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\Geocoding\AddressComparator;
use ChurchCRM\Utils\GeoUtils;
use Tester\Assert;

require dirname(__DIR__, 3) . '/bootstrap.php';

// The state lists are read from the application's locale files.
(new ReflectionProperty(SystemURLs::class, 'documentRoot'))->setValue(null, APP_ROOT);

$stored = static fn (string $street, string $city = 'New York', string $state = 'NY', string $zip = '10118', string $country = 'US'): array => compact('street', 'city', 'state', 'zip', 'country');
$census = ['street' => '350 5TH AVE', 'city' => 'NEW YORK', 'state' => 'NY', 'zip' => '10118', 'country' => 'United States'];

Assert::same([], AddressComparator::differences($stored('350 5th Avenue'), $census), 'Capitals and abbreviations are not differences');
Assert::same(
    [],
    AddressComparator::differences($stored('350 Fifth Ave. Suite 3300', 'new york', 'New York', '10118-0110', 'USA'), $census),
    'Spelled-out words, a unit, ZIP+4 and state or country names are not differences',
);
Assert::same([], AddressComparator::differences($stored('350 5th'), $census), 'A missing street suffix is not a difference');
Assert::same(['zip' => '10118'], AddressComparator::differences($stored('350 5th Avenue', zip: '10001'), $census));
Assert::same(['country' => 'US'], AddressComparator::differences($stored('350 5th Avenue', country: ''), $census));
Assert::same(['state' => 'NY'], AddressComparator::differences($stored('350 5th Avenue', state: 'NJ'), $census));
Assert::same(['city' => 'New York', 'state' => 'NY'], AddressComparator::differences($stored('350 5th Avenue', 'Brooklyn', ''), $census));
Assert::same(
    ['street' => '350 5th Ave Apt 4'],
    AddressComparator::differences($stored('351 5th Avenue Apt 4'), $census),
    'A corrected house number keeps the stored unit',
);
Assert::same(
    [],
    AddressComparator::differences($stored('350 5th Avenue', zip: '10001'), ['street' => '5th Avenue', 'city' => 'New York', 'zip' => '10010', 'countryCode' => 'US']),
    'A match without the house number is only a road',
);
Assert::same(
    [],
    AddressComparator::differences(
        $stored('350 5th Ave'),
        ['street' => '350 5th Avenue', 'city' => 'City of New York', 'state' => 'Nueva York', 'stateCode' => 'NY', 'zip' => '10118', 'country' => 'Estados Unidos', 'countryCode' => 'US'],
    ),
    'Localized names are compared by their codes',
);
Assert::same(
    [],
    AddressComparator::differences(
        $stored('10 Downing Street', 'London', '', 'SW1A 2AA', 'GB'),
        ['street' => '10 Downing Street', 'city' => 'London', 'state' => 'England', 'stateCode' => 'ENG', 'zip' => 'SW1A 2AA', 'countryCode' => 'GB'],
    ),
    'A blank region is normal outside countries that address by state',
);

Assert::same('123 Winchester', GeoUtils::normalizeStreet('123 Winchester'), 'A street name ending like a unit word is kept');
Assert::same('9 Lotus', GeoUtils::normalizeStreet('9 Lotus'));
Assert::same('708 SW 16th Ave', GeoUtils::normalizeStreet('708 SW 16th Ave Apt 215'));
Assert::same('1 Main', GeoUtils::normalizeStreet('1 Main Apt215'));
