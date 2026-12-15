<?php

declare(strict_types=1);

use ChurchCRM\Service\PeopleReportService;
use Tester\Assert;

require dirname(__DIR__, 2) . '/bootstrap.php';

Assert::same(50, PeopleReportService::attendancePercentage(2, 4), 'an exact 50% shows as 50%');
Assert::false(PeopleReportService::attendancePercentage(2, 4) < 50, 'an exact 50% is not below a 50% threshold');

Assert::same(49, PeopleReportService::attendancePercentage(100, 201), 'just under 50% shows as 49%, not a rounded 50%');
Assert::true(PeopleReportService::attendancePercentage(100, 201) < 50, 'just under 50% is below a 50% threshold');

Assert::same(50, PeopleReportService::attendancePercentage(101, 201), 'just over 50% shows as 50%');
Assert::false(PeopleReportService::attendancePercentage(101, 201) < 50, 'just over 50% is not below a 50% threshold');

Assert::same(0, PeopleReportService::attendancePercentage(0, 4), 'no attendance shows as 0%');
Assert::same(99, PeopleReportService::attendancePercentage(199, 200), 'missing one event never shows as 100%');
Assert::same(100, PeopleReportService::attendancePercentage(4, 4), 'full attendance shows as 100%');

Assert::same(99, PeopleReportService::averageAttendancePercentage(398, 2, 200), 'an average just under 100% shows as 99%, not a rounded 100%');
Assert::same(100, PeopleReportService::averageAttendancePercentage(8, 2, 4), 'full attendance averages 100%');
Assert::same(0, PeopleReportService::averageAttendancePercentage(0, 0, 4), 'an empty report averages 0%');
Assert::same(0, PeopleReportService::averageAttendancePercentage(0, 4, 0), 'a report with no events averages 0%');
Assert::same(43, PeopleReportService::averageAttendancePercentage(7, 4, 4), 'the average is rounded down like each row (7 of 16 is 43%)');
