<?php

declare(strict_types=1);

use ChurchCRM\Utils\DateTimeUtils;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

$zone = new DateTimeZone('America/Chicago');
$shift = static fn (string $from, int $months): string => DateTimeUtils::addMonthsClamped(new DateTimeImmutable($from, $zone), $months)
    ->format('Y-m-d H:i:s e');

Assert::same('2025-02-28 10:30:00 America/Chicago', $shift('2025-03-31 10:30:00', -1));
Assert::same('2024-02-29 10:30:00 America/Chicago', $shift('2024-03-31 10:30:00', -1));
Assert::same('2025-02-28 10:30:00 America/Chicago', $shift('2025-01-31 10:30:00', 1));
Assert::same('2024-02-29 10:30:00 America/Chicago', $shift('2024-01-31 10:30:00', 1));
Assert::same('2025-02-28 00:00:00 America/Chicago', $shift('2024-02-29 00:00:00', 12));
Assert::same('2023-02-28 00:00:00 America/Chicago', $shift('2024-02-29 00:00:00', -12));
Assert::same('2025-06-30 08:00:00 America/Chicago', $shift('2024-12-31 08:00:00', 6));
Assert::same('2024-11-30 08:00:00 America/Chicago', $shift('2025-05-31 08:00:00', -6));
Assert::same('2025-04-15 09:00:00 America/Chicago', $shift('2025-03-15 09:00:00', 1));
Assert::same('2026-01-31 09:00:00 America/Chicago', $shift('2025-12-31 09:00:00', 1));
Assert::same('2025-03-31 09:00:00 America/Chicago', $shift('2025-03-31 09:00:00', 0));
