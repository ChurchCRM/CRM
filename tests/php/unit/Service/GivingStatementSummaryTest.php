<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Config;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\Service\GivingStatementService;
use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';

SystemURLs::init('', '', dirname(__DIR__, 4) . '/src');

$configs = [];
foreach ([
    'sThousandsSeparator' => ',',
    'sDecimalSeparator' => '.',
    'sCurrency' => '$',
    'sCurrencyPosition' => 'before',
] as $name => $value) {
    $row = new Config();
    $row->setName($name);
    $row->setValue($value);
    $configs[] = $row;
}
SystemConfig::init($configs, false);

$familyA = new Family();
$familyA->setId(1);
$familyA->setName('Smith');
$familyA->setDateDeactivated(null);

$makePayment = static function (int $id, string $groupKey, string $amount, ?Family $family): Pledge {
    $pledge = new Pledge();
    $pledge->setId($id);
    $pledge->setGroupKey($groupKey);
    $pledge->setAmount($amount);
    $pledge->setNonDeductible('0.00');
    if ($family !== null) {
        $pledge->setFamId($family->getId());
        $pledge->setFamily($family);
    }

    return $pledge;
};

// One check split across two funds shares one group key: 1 gift, 2 allocations, $100.00 total.
$groups = [
    'family-1' => [
        $makePayment(1, 'chk-1', '60.00', $familyA),
        $makePayment(2, 'chk-1', '40.00', $familyA),
    ],
];
$anonymous = [
    $makePayment(3, 'anon-1', '25.00', null),
];

$summary = GivingStatementService::summary($groups, $anonymous);

Assert::same(1, $summary['statements']);
Assert::same(0, $summary['inactive']);
Assert::same(1, $summary['gifts']);
Assert::same(2, $summary['allocations']);
Assert::contains('100.00', $summary['total']);

Assert::same(1, $summary['anonymous']['gifts']);
Assert::same(1, $summary['anonymous']['allocations']);
Assert::contains('25.00', $summary['anonymous']['total']);

Assert::same(2, $summary['csvGifts']);
Assert::same(3, $summary['csvAllocations']);
Assert::contains('125.00', $summary['csvTotal']);

Assert::count(1, $summary['recipients']);
Assert::same('Smith', $summary['recipients'][0]['name']);
Assert::same(1, $summary['recipients'][0]['gifts']);
Assert::same(2, $summary['recipients'][0]['allocations']);
Assert::contains('100.00', $summary['recipients'][0]['total']);
Assert::false($summary['recipients'][0]['inactive']);
Assert::false($summary['recipients'][0]['deceased']);
