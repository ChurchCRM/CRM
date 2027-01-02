<?php

declare(strict_types=1);

use ChurchCRM\Service\EventListWindow;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$today = new DateTimeImmutable('2026-12-22');
$window = static fn (array $query): array => EventListWindow::fromQuery($query, $today);

// Neither bound: 12 months either side of today, whole days.
Assert::same(['2025-12-22 00:00:00', '2027-12-22 23:59:59'], $window([]));
Assert::same(['2025-12-22 00:00:00', '2027-12-22 23:59:59'], $window(['start' => '', 'end' => '']));

// Both bounds: exactly what was asked, end day included.
Assert::same(['2016-01-01 00:00:00', '2018-12-31 23:59:59'], $window(['start' => '2016-01-01', 'end' => '2018-12-31']));
Assert::same(['2026-12-22 00:00:00', '2026-12-22 23:59:59'], $window(['start' => '2026-12-22', 'end' => '2026-12-22']));

// One bound: the other is 12 months from it, so the request is still bounded.
Assert::same(['2030-01-01 00:00:00', '2031-01-01 23:59:59'], $window(['start' => '2030-01-01']));
Assert::same(['2019-06-15 00:00:00', '2020-06-15 23:59:59'], $window(['end' => '2020-06-15']));
Assert::same(['2024-02-29 00:00:00', '2025-03-01 23:59:59'], $window(['start' => '2024-02-29']), 'a leap day rolls over like PHP date arithmetic');

// Bad dates are refused with the message the API returns.
foreach (['2026-13-01', '2026-02-30', 'abc', '2026-1-5', '26-01-01', '2026/01/01', ' 2026-01-01', '2026-01-01T10:00:00', '0'] as $bad) {
    Assert::exception(
        static fn () => $window(['start' => $bad]),
        InvalidArgumentException::class,
        'Dates must be written as YYYY-MM-DD.',
    );
    Assert::exception(
        static fn () => $window(['end' => $bad]),
        InvalidArgumentException::class,
        'Dates must be written as YYYY-MM-DD.',
    );
}
Assert::exception(static fn () => $window(['start' => ['2026-01-01']]), InvalidArgumentException::class, 'Dates must be written as YYYY-MM-DD.');

// Start after end.
Assert::exception(
    static fn () => $window(['start' => '2026-12-31', 'end' => '2026-01-01']),
    InvalidArgumentException::class,
    'The start date must not be after the end date.',
);
// A lone end earlier than the day it implies is fine; a lone start never fails.
Assert::same(['1999-12-31 00:00:00', '2000-12-31 23:59:59'], $window(['start' => '1999-12-31']));