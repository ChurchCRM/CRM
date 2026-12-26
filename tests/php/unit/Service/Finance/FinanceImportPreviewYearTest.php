<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Service\FinanceImportService;
use Tester\Assert;

require dirname(__DIR__, 3) . '/bootstrap.php';

$configs = new ReflectionProperty(SystemConfig::class, 'configs');
$setFiscalMonth = static function (int $month) use ($configs): void {
    $configs->setValue(null, ['iFYMonth' => new readonly class($month) {
        public function __construct(private int $month) {}
        public function getValue(): string { return (string) $this->month; }
    }]);
};

$records = [
    2 => ['type' => 'Payment', 'fund' => 'General', 'date' => '2022-03-15', 'cents' => 10010, 'check' => 0],
    3 => ['type' => 'Payment', 'fund' => 'General', 'date' => '2022-08-01', 'cents' => 4020, 'check' => 0],
    4 => ['type' => 'Payment', 'fund' => 'General', 'date' => '2023-01-15', 'cents' => 2530, 'check' => 0],
    5 => ['type' => 'Payment', 'fund' => 'General', 'date' => '2024-02-01', 'cents' => 99999, 'check' => 0],
    6 => ['type' => 'Payment', 'fund' => 'General', 'date' => '2022-03-15', 'cents' => 10010, 'check' => 0],
    7 => ['type' => 'Pledge', 'fund' => 'General', 'date' => '2022-05-15', 'cents' => 27550, 'check' => 0],
];
$matches = [2 => 2, 3 => 2, 4 => 2, 5 => null, 6 => 2, 7 => 2];
$funds = ['General' => ['id' => null, 'name' => 'General Fund']];
$service = new FinanceImportService();

$calendar = [
    'Payment' => [
        '2022' => ['label' => '2022', 'count' => 2, 'cents' => 14030],
        '2023' => ['label' => '2023', 'count' => 1, 'cents' => 2530],
    ],
    'Pledge' => [
        '2022' => ['label' => '2022', 'count' => 1, 'cents' => 27550],
    ],
];

$setFiscalMonth(1);
$january = $service->preview($records, $matches, $funds);
Assert::same(5, $january['matched']);
Assert::same(1, $january['unmatched']);
Assert::same(4, $january['imported']);
Assert::same([5 => 'unmatched', 6 => 'duplicate'], $january['skipped']);
Assert::same($calendar, $january['byYear']);
Assert::same([
    'Payment' => [
        26 => ['label' => '2022', 'count' => 2, 'cents' => 14030],
        27 => ['label' => '2023', 'count' => 1, 'cents' => 2530],
    ],
    'Pledge' => [
        26 => ['label' => '2022', 'count' => 1, 'cents' => 27550],
    ],
], $january['byFiscalYear']);

$setFiscalMonth(7);
$july = $service->preview($records, $matches, $funds);
Assert::same($calendar, $july['byYear'], 'Calendar totals stay on the gift date');
Assert::same([
    'Payment' => [
        26 => ['label' => '2021/22', 'count' => 1, 'cents' => 10010],
        27 => ['label' => '2022/23', 'count' => 2, 'cents' => 6550],
    ],
    'Pledge' => [
        26 => ['label' => '2021/22', 'count' => 1, 'cents' => 27550],
    ],
], $july['byFiscalYear']);

$included = $service->preview($records, $matches, $funds, [6 => $july['matches'][6]]);
Assert::same(5, $included['imported']);
Assert::same([5 => 'unmatched'], $included['skipped']);
Assert::same(['label' => '2021/22', 'count' => 2, 'cents' => 20020], $included['byFiscalYear']['Payment'][26]);
Assert::same(24040, $included['byYear']['Payment']['2022']['cents']);
