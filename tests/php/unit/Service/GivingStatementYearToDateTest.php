<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Config;
use ChurchCRM\Service\GivingStatementService;
use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';

SystemURLs::init('', '', dirname(__DIR__, 4) . '/src');

$configure = static function (array $values): void {
    $rows = [];
    foreach ($values as $name => $value) {
        $row = new Config();
        $row->setName($name);
        $row->setValue($value);
        $rows[] = $row;
    }
    SystemConfig::init($rows, false);
};

$periods = [
    'calendar year' => [['sGivingStatementPeriod' => 'calendar'], '2026-01-01', '2026-12-31', '2026'],
    'fiscal year from July' => [['sGivingStatementPeriod' => 'fiscal', 'iFYMonth' => '7'], '2025-07-01', '2026-06-30', '2025/26'],
];

foreach ($periods as $name => [$config, $start, $end, $label]) {
    $configure($config);
    $period = GivingStatementService::periodForYear(2026);
    Assert::same([$start, $end, $label], [$period['startDate'], $period['endDate'], $period['label']], $name);

    $days = [
        'day before the start' => [(new DateTimeImmutable($start))->modify('-1 day')->format('Y-m-d'), false],
        'start date' => [$start, true],
        'day before the end' => [(new DateTimeImmutable($end))->modify('-1 day')->format('Y-m-d'), true],
        'end date' => [$end, false],
        'day after the end' => [(new DateTimeImmutable($end))->modify('+1 day')->format('Y-m-d'), false],
    ];
    foreach ($days as $day => [$asOf, $inProgress]) {
        Assert::same($inProgress, GivingStatementService::isYearToDate($start, $end, $asOf), "$name, $day");
        Assert::same($inProgress ? "$label (year to date)" : $label, GivingStatementService::yearLabel(2026, $asOf), "$name, $day label");
    }
}
