<?php

use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;

$tiles = [
    'attendanceEvents' => [gettext('Total Events'), $attendance['totalEvents']],
    'attendanceAttendedOnce' => [gettext('Attended at Least Once'), sprintf('%d / %d', $attendance['attendedOnce'], count($attendance['rows']))],
    'attendanceAverage' => [gettext('Average Attendance'), $attendance['average'] . '%'],
    'attendanceBelow' => [gettext('Below Threshold'), $attendance['belowThreshold']],
];
$weeks = array_map(
    static fn (array $week): array => $week + ['label' => DateTimeUtils::formatForDatePicker($week['start'])],
    $attendance['weeks']
);
?>
<div class="row row-cards mb-3">
    <?php foreach ($tiles as $tileId => [$label, $value]) : ?>
    <div class="col-6 col-lg-3">
        <div class="card card-sm">
            <div class="card-body">
                <div class="text-secondary"><?= InputUtils::escapeHTML($label) ?></div>
                <div class="h2 mb-0" id="<?= $tileId ?>"><?= InputUtils::escapeHTML((string) $value) ?></div>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
</div>
<?php if ($attendance['totalEvents'] > 0) : ?>
<div class="card mb-3">
    <div class="card-header">
        <h3 class="card-title"><?= gettext('Weekly Attendance') ?></h3>
    </div>
    <div class="card-body">
        <div id="attendanceChart"
             data-series-name="<?= InputUtils::escapeAttribute(gettext('People')) ?>"
             data-weeks="<?= InputUtils::escapeAttribute(json_encode($weeks, JSON_THROW_ON_ERROR)) ?>"></div>
    </div>
</div>
<?php endif; ?>
