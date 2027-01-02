<?php

use ChurchCRM\Service\SundaySchoolService;

/** @var string $gapStatus one of the SundaySchoolService::TEACHER_* statuses */

$badges = [
    SundaySchoolService::TEACHER_NOT_USER => ['bg-warning-lt text-warning', 'fa-triangle-exclamation', gettext('Not a user yet, cannot sign in')],
    SundaySchoolService::TEACHER_NO_EMAIL => ['bg-warning-lt text-warning', 'fa-triangle-exclamation', gettext('Not a user yet, cannot be invited without an email')],
    SundaySchoolService::TEACHER_INVITED  => ['bg-info-lt text-info', 'fa-envelope-circle-check', gettext('Invited, has not signed in yet')],
];
[$badgeClass, $badgeIcon, $badgeText] = $badges[$gapStatus];
?>
<span class="badge <?= $badgeClass ?>" data-teacher-sign-in="<?= $gapStatus ?>"><i class="fa-solid <?= $badgeIcon ?> me-1"></i><?= $badgeText ?></span>
