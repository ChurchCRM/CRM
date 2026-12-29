<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\GeoUtils;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

SystemURLs::init('', [], APP_ROOT);

$cases = [
    'kilometers' => ['111', '20015'],
    'miles' => ['69.1', '12437'],
];

foreach ($cases as $unit => [$ordinaryDistance, $antipodalDistance]) {
    SystemConfig::init([new class($unit) {
        public function __construct(private readonly string $value)
        {
        }

        public function getName(): string
        {
            return 'sDistanceUnit';
        }

        public function getValue(): string
        {
            return $this->value;
        }
    }], false);

    Assert::same(
        '0.00',
        GeoUtils::latLonDistance(30.618755, -65.929271, 30.618755, -65.929271),
        $unit . ': identical coordinates'
    );

    Assert::same(
        $ordinaryDistance,
        GeoUtils::latLonDistance(0, 0, 0, 1),
        $unit . ': ordinary distance'
    );

    Assert::same(
        $antipodalDistance,
        GeoUtils::latLonDistance(30.618755, -65.929271, -30.618755, 114.070729),
        $unit . ': antipodal coordinates'
    );
}
