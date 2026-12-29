<?php

declare(strict_types=1);

use ChurchCRM\Utils\GeoUtils;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$cases = [
    'ordinal suffix kept'                  => ['350 5th Avenue', '350 5th Avenue'],
    'numbered street gets its suffix'      => ['350 5 Avenue', '350 5th Avenue'],
    'suffix after a direction'             => ['NW 10 Street', 'NW 10th Street'],
    'teens take th'                        => ['12 SW 11 Lane', '12 SW 11th Lane'],
    'street number with no house number'   => ['5 Avenue', '5th Avenue'],
    'house number before a lettered road'  => ['6047 Avenue F', '6047 Avenue F'],
    'route number left alone'              => ['4210 FM 1960 Rd W', '4210 FM 1960 Rd W'],
    'trailing unit dropped'                => ['350 5 Avenue Suite 3300', '350 5th Avenue'],
    'stacked units dropped'                => ['350 5 Avenue Apt 215 Suite 3300', '350 5th Avenue'],
    'city tail kept'                       => ['350 5 Avenue, New York, NY 10118', '350 5th Avenue, New York, NY 10118'],
    'unit-only tail dropped'               => ['708 SW 16th Ave, Apt 212', '708 SW 16th Ave'],
    'whitespace collapsed'                 => ["  350   5\tAvenue ", '350 5th Avenue'],
    'empty'                                => ['', ''],
];

foreach ($cases as $label => [$input, $expected]) {
    Assert::same($expected, GeoUtils::normalizeStreet($input), $label);
}
