<?php

declare(strict_types=1);

use ChurchCRM\Utils\MapTiles;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$custom = 'https://tiles.example.org:8443/osm/{z}/{x}/{y}.png?key=abc&v=1';
Assert::same($custom, MapTiles::normalize(" $custom "));
Assert::same('https://tiles.example.org:8443', MapTiles::getOrigin($custom));
foreach ([
    '',
    'http://tiles.example.org/{z}/{x}/{y}.png',
    'https://tiles.example.org/tile.png',
    'https://a.example.org;script-src *//{z}/{x}/{y}.png',
    "https://tiles.example.org/{z}/{x}/{y}.png\r\nX-Evil: 1",
] as $bad) {
    Assert::same(MapTiles::DEFAULT_URL, MapTiles::normalize($bad));
}
