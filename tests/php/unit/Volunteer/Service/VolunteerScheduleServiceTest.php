<?php
declare(strict_types=1);
use ChurchCRM\model\ChurchCRM\Event;
use ChurchCRM\model\ChurchCRM\VolunteerSchedule;
use ChurchCRM\Volunteer\Service\VolunteerScheduleService;
use Tester\Assert;
require dirname(__DIR__, 3) . '/bootstrap.php';
$event = (new Event())->setStart('2026-12-30 00:00:00')->setEnd('2026-12-31 00:00:00');
$schedule = (new VolunteerSchedule())->setStartOffsetMinutes(-60)->setEndOffsetMinutes(60);
$window = (new VolunteerScheduleService())->shiftedWindow($event, $schedule);
Assert::same('2026-12-30 00:00:00', $window['start']->format('Y-m-d H:i:s'));
Assert::same('2026-12-30 23:59:59', $window['end']->format('Y-m-d H:i:s'));
Assert::true($window['allDay']);

$timed = (new Event())->setStart('2026-12-30 01:00:00')->setEnd('2026-12-30 02:00:00');
$window = (new VolunteerScheduleService())->shiftedWindow($timed, $schedule);
Assert::same('2026-12-30 00:00:00', $window['start']->format('Y-m-d H:i:s'));
Assert::same('2026-12-30 03:00:00', $window['end']->format('Y-m-d H:i:s'));
Assert::false($window['allDay']);
