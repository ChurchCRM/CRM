<?php

use ChurchCRM\dto\Cart;
use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\Service\SundaySchoolService;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\MiscUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

// Pre-calculate stats
$totalStudents = count($thisClassChildren);
$maleCount     = 0;
$femaleCount   = 0;
foreach ($thisClassChildren as $child) {
    if ($child['kidGender'] === 1) { $maleCount++; }
    elseif ($child['kidGender'] === 2) { $femaleCount++; }
}
$teacherCount = count($rsTeachers);

// Everyone in the class with a birthday, by month and then day.
$today            = DateTimeUtils::getToday();
$currentMonth     = (int) $today->format('n');
$birthdaysByMonth = array_fill(1, 12, []);
foreach ($rsTeachers as $teacher) {
    if ($teacher->getBirthMonth() && $teacher->getBirthDay()) {
        $birthdaysByMonth[(int) $teacher->getBirthMonth()][] = ['id' => (int) $teacher->getId(), 'day' => (int) $teacher->getBirthDay(), 'name' => $teacher->getFullName()];
    }
}
foreach ($thisClassChildren as $child) {
    if (!$child['deceased'] && $child['birthMonth'] && $child['birthDay']) {
        $birthdaysByMonth[(int) $child['birthMonth']][] = ['id' => (int) $child['kidId'], 'day' => (int) $child['birthDay'], 'name' => $child['firstName'] . ' ' . $child['LastName']];
    }
}
$monthNames = [1 => gettext('Jan'), gettext('Feb'), gettext('Mar'), gettext('Apr'), gettext('May'), gettext('June'),
    gettext('July'), gettext('Aug'), gettext('Sept'), gettext('Oct'), gettext('Nov'), gettext('Dec')];

// 2000 is a leap year, so 29 February stays in February.
$formatDayOfMonth = static fn (int $month, int $day): string => (clone $today)
    ->setDate(2000, $month, $day)
    ->format(SystemConfig::getValue('sDateFormatNoYear'));

// The cake next to a name marks a birthday within a week.
$birthdayBadge = static function (?int $days) use ($today): string {
    if ($days === null) {
        return '';
    }
    $label = match ($days) {
        0 => gettext('Today'),
        1 => gettext('Tomorrow'),
        default => (clone $today)->modify("+$days days")->format(SystemConfig::getValue('sDateFormatNoYear')),
    };

    $label = InputUtils::escapeAttribute($label);

    return '<span class="text-warning ss-birthday" role="img" title="' . $label . '" aria-label="' . $label . '"><i class="fa-solid fa-cake-candles"></i></span>';
};

$rosterColumns = [
    'grade'  => gettext('Grade'),
    'age'    => gettext('Age'),
    'mobile' => gettext('Mobile'),
    'email'  => gettext('Email'),
    'father' => gettext('Father'),
    'mother' => gettext('Mother'),
];

// Available properties for the "Assign" dropdown
$availableProperties = [];
if ($bCanManageGroups) {
    foreach ($allGroupPropertyDefs as $propDefObj) {
        if (!in_array($propDefObj->getProId(), $rsAssignedPropertyIds, true)) {
            $availableProperties[] = [
                'pro_ID'     => $propDefObj->getProId(),
                'pro_Name'   => gettext($propDefObj->getProName()),
                'pro_Prompt' => (string) $propDefObj->getProPrompt(),
            ];
        }
    }
}
?>

<?php if ($aTeacherLink !== null): ?>
<div class="alert alert-info d-flex align-items-center" role="alert" id="class-teachers-managed-note">
    <i class="fa-solid fa-circle-info me-2"></i>
    <div>
        <?= sprintf(
            gettext('Teachers of this class are managed in Ministries → %1$s → %2$s.'),
            '<strong>' . InputUtils::escapeHTML($aTeacherLink['ministryName']) . '</strong>',
            '<strong>' . InputUtils::escapeHTML($aTeacherLink['teamName']) . '</strong>'
        ) ?>
        <?php if ($aTeacherLink['canOpenMinistry']): ?>
        <a href="<?= $sRootPath ?>/ministries/<?= (int) $aTeacherLink['ministryId'] ?>" class="alert-link ms-1">
            <?= gettext('Open the ministry') ?>
        </a>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<!-- Stat Cards Row -->
<div class="row mb-3">
    <div class="col-6 col-lg">
        <div class="card card-sm">
            <div class="card-body">
                <div class="row align-items-center">
                    <div class="col-auto"><span class="bg-primary text-white avatar rounded-circle"><i class="fa-solid fa-users icon"></i></span></div>
                    <div class="col"><div class="fw-medium"><?= $totalStudents ?></div><div class="text-body-secondary"><?= gettext('Enrolled') ?></div></div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg">
        <div class="card card-sm">
            <div class="card-body">
                <div class="row align-items-center">
                    <div class="col-auto"><span class="bg-azure text-white avatar rounded-circle"><i class="fa-solid fa-child icon"></i></span></div>
                    <div class="col"><div class="fw-medium"><?= $maleCount ?></div><div class="text-body-secondary"><?= gettext('Boys') ?></div></div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg">
        <div class="card card-sm">
            <div class="card-body">
                <div class="row align-items-center">
                    <div class="col-auto"><span class="bg-danger text-white avatar rounded-circle"><i class="fa-solid fa-child-dress icon"></i></span></div>
                    <div class="col"><div class="fw-medium"><?= $femaleCount ?></div><div class="text-body-secondary"><?= gettext('Girls') ?></div></div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg">
        <div class="card card-sm">
            <div class="card-body">
                <div class="row align-items-center">
                    <div class="col-auto"><span class="bg-success text-white avatar rounded-circle"><i class="fa-solid fa-person-chalkboard icon"></i></span></div>
                    <div class="col"><div class="fw-medium"><?= $teacherCount ?></div><div class="text-body-secondary"><?= gettext('Teachers') ?></div></div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg">
        <div class="card card-sm">
            <div class="card-body">
                <div class="row align-items-center">
                    <div class="col-auto">
                        <?php if ($thisGroup && $thisGroup->isActive()): ?>
                        <span class="bg-success text-white avatar rounded-circle"><i class="fa-solid fa-circle-check icon"></i></span>
                        <?php else: ?>
                        <span class="bg-danger text-white avatar rounded-circle"><i class="fa-solid fa-circle-xmark icon"></i></span>
                        <?php endif; ?>
                    </div>
                    <div class="col">
                        <div class="fw-medium">
                            <?php if ($thisGroup && $thisGroup->isActive()): ?>
                            <span class="badge bg-success-lt text-success"><?= gettext('Active') ?></span>
                            <?php else: ?>
                            <span class="badge bg-danger-lt text-danger"><?= gettext('Inactive') ?></span>
                            <?php endif; ?>
                        </div>
                        <div class="text-body-secondary"><?= gettext('Status') ?></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

    <!-- Action Toolbar (ghost buttons — matches group view) -->
    <div id="ss-action-toolbar" class="d-flex align-items-center mb-3 gap-2 flex-wrap d-print-none">
        <a class="btn btn-ghost-success" href="<?= $sRootPath ?>/groups/view/<?= $iGroupId ?>">
            <i class="fa-solid fa-user-plus me-1"></i><?= gettext('Add Students') ?>
        </a>
        <?php if ($bCanManageGroups): ?>
        <a class="btn btn-ghost-primary" href="<?= $sRootPath ?>/groups/editor/<?= $iGroupId ?>">
            <i class="fa-solid fa-pen me-1"></i><?= gettext('Edit Class') ?>
        </a>
        <?php endif; ?>
        <div class="dropdown">
            <button class="btn btn-ghost-secondary dropdown-toggle" data-bs-toggle="dropdown" data-bs-display="static" id="ssReportsDropdownBtn">
                <i class="fa-solid fa-print me-1"></i><?= gettext('Reports') ?>
            </button>
            <div class="dropdown-menu">
                <a class="dropdown-item" id="reportClassList" href="<?= $sRootPath ?>/groups/sundayschool/reports/class-list?GroupID=<?= $iGroupId ?>" target="_blank" rel="noopener">
                    <i class="fa-solid fa-list me-2"></i><?= gettext('Class List') ?>
                </a>
                <?php if ($bCanManageAllGroups): ?>
                <a class="dropdown-item" id="reportPhotoBook" href="<?= $sRootPath ?>/groups/reports/photo-book?GroupID=<?= $iGroupId ?>" target="_blank" rel="noopener">
                    <i class="fa-solid fa-book me-2"></i><?= gettext('Photo Book') ?>
                </a>
                <?php endif; ?>
                <?php if ($bCanManageAllGroups): ?>
                <form method="POST" action="<?= $sRootPath ?>/groups/reports">
                    <input type="hidden" name="GroupID" value="<?= (int) $iGroupId ?>">
                    <button type="submit" class="dropdown-item">
                        <i class="fa-solid fa-address-book me-2"></i><?= gettext('Group Directory') ?>
                    </button>
                </form>
                <?php endif; ?>
            </div>
        </div>
        <a class="btn btn-ghost-info" href="<?= $sRootPath ?>/people/map?groupId=<?= $iGroupId ?>">
            <i class="fa-solid fa-map-location-dot me-1"></i><?= gettext('Map') ?>
        </a>
        <?php if ($canEmail): ?>
        <button type="button" class="btn btn-ghost-secondary"
                data-email-composer
                data-email-endpoint="groups/<?= (int) $iGroupId ?>/sundayschool/emails"
                data-email-title="<?= htmlspecialchars(gettext('Email') . ' ' . $iGroupName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
            <i class="fa-solid fa-paper-plane me-1"></i><?= gettext('Email') ?>
        </button>
        <?php endif; ?>
        <div class="dropdown">
            <button class="btn btn-ghost-secondary dropdown-toggle" data-bs-toggle="dropdown" data-bs-display="static" id="ssTextDropdownBtn">
                <i class="fa-solid fa-mobile-screen me-1"></i><?= gettext('Text') ?>
            </button>
            <div class="dropdown-menu" id="ssTextDropdownMenu">
                <div class="text-center py-2 text-body-secondary"><i class="fa-solid fa-spinner fa-spin me-1"></i><?= gettext('Loading...') ?></div>
            </div>
        </div>
        <?php if ($bCanManageGroups): ?>
        <div class="dropdown ms-auto">
            <button class="btn btn-ghost-secondary dropdown-toggle" data-bs-toggle="dropdown" data-bs-display="static">
                <i class="fa-solid fa-ellipsis-vertical me-1"></i><?= gettext('Actions') ?>
            </button>
            <div class="dropdown-menu dropdown-menu-end">
                <h6 class="dropdown-header"><?= gettext('Copy to Group') ?></h6>
                <?php if ($aTeacherLink === null): ?>
                <a class="dropdown-item ss-copy-role" data-role="all" href="#"><i class="fa-solid fa-users me-2"></i><?= gettext('All Members') ?></a>
                <?php endif; ?>
                <a class="dropdown-item ss-copy-role" data-role="Student" href="#"><i class="fa-solid fa-child me-2"></i><?= gettext('Students') ?> <span class="badge bg-secondary-lt text-secondary ms-1"><?= $totalStudents ?></span></a>
                <?php if ($aTeacherLink === null): ?>
                <a class="dropdown-item ss-copy-role" data-role="Teacher" href="#"><i class="fa-solid fa-person-chalkboard me-2"></i><?= gettext('Teachers') ?> <span class="badge bg-secondary-lt text-secondary ms-1"><?= $teacherCount ?></span></a>
                <?php endif; ?>
                <div class="dropdown-divider"></div>
                <h6 class="dropdown-header"><?= gettext('Move to Group') ?></h6>
                <?php if ($aTeacherLink === null): ?>
                <a class="dropdown-item ss-move-role" data-role="all" href="#"><i class="fa-solid fa-users me-2"></i><?= gettext('All Members') ?></a>
                <?php endif; ?>
                <a class="dropdown-item ss-move-role" data-role="Student" href="#"><i class="fa-solid fa-child me-2"></i><?= gettext('Students') ?> <span class="badge bg-secondary-lt text-secondary ms-1"><?= $totalStudents ?></span></a>
                <?php if ($aTeacherLink === null): ?>
                <a class="dropdown-item ss-move-role" data-role="Teacher" href="#"><i class="fa-solid fa-person-chalkboard me-2"></i><?= gettext('Teachers') ?> <span class="badge bg-secondary-lt text-secondary ms-1"><?= $teacherCount ?></span></a>
                <?php endif; ?>
                <?php if ($thisGroup && $thisGroup->getHasSpecialProps()): ?>
                <div class="dropdown-divider"></div>
                <a class="dropdown-item" href="<?= $sRootPath ?>/groups/<?= $iGroupId ?>/properties/form">
                    <i class="fa-solid fa-rectangle-list me-2"></i><?= gettext('Edit Member Properties Form') ?>
                </a>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>

<div class="row">
    <!-- LEFT COLUMN: Actions, Teachers, Students -->
    <div class="col-lg-8">

        <!-- Teachers Card -->
        <?php if ($teacherCount > 0): ?>
        <div class="card mb-3">
            <div class="card-header d-flex align-items-center">
                <h5 class="card-title mb-0"><i class="fa-solid fa-person-chalkboard me-2"></i><?= gettext('Teachers') ?></h5>
                <span class="badge bg-success-lt text-success ms-2"><?= $teacherCount ?></span>
            </div>
            <div class="card-body py-2">
                <div class="row g-2">
                <?php foreach ($rsTeachers as $teacher):
                    $phone = $teacher->getCellPhone() ?: $teacher->getHomePhone();
                    $phoneHref = MiscUtils::formatPhoneForTel($phone);
                ?>
                <div class="col-md-6 ss-member" data-person-id="<?= $teacher->getId() ?>" data-role="Teacher">
                    <div class="row g-2 align-items-center flex-nowrap">
                        <div class="col-auto">
                            <a href="<?= $teacher->getViewURI() ?>">
                                <span class="avatar avatar-sm">
                                    <img data-image-entity-type="person" data-image-entity-id="<?= $teacher->getId() ?>"
                                         alt="<?= InputUtils::escapeAttribute($teacher->getFirstName() . ' ' . $teacher->getLastName()) ?>" />
                                </span>
                            </a>
                        </div>
                        <div class="col text-truncate">
                            <a href="<?= $teacher->getViewURI() ?>">
                                <strong><?= InputUtils::escapeHTML($teacher->getFirstName() . ' ' . $teacher->getLastName()) ?></strong>
                            </a>
                            <span class="ms-2"><?= $birthdayBadge($teacher->daysUntilBirthday(7)) ?></span>
                            <?php if (isset($teacherSignInGaps[$teacher->getId()])):
                                $gapStatus = $teacherSignInGaps[$teacher->getId()]['status'];
                                include __DIR__ . '/partials/teacher-sign-in-badge.php';
                                if ($gapStatus === SundaySchoolService::TEACHER_NOT_USER && $canInviteUsers): ?>
                            <a class="btn btn-sm btn-outline-primary ms-1" data-teacher-invite="<?= (int) $teacher->getId() ?>" href="<?= $sRootPath ?>/admin/system/users/new?personId=<?= (int) $teacher->getId() ?>"><i class="fa-solid fa-user-plus me-1"></i><?= gettext('Invite as user') ?></a>
                                <?php elseif ($gapStatus === SundaySchoolService::TEACHER_NO_EMAIL): ?>
                            <a class="ms-1 small" href="<?= $sRootPath ?>/people/person/<?= (int) $teacher->getId() ?>/edit"><?= gettext('Add an email first') ?></a>
                                <?php endif;
                            endif; ?>
                        </div>
                        <div class="col-auto d-flex gap-1">
                            <?php if ($teacher->getEmail() && $canEmail): ?>
                            <button type="button" class="btn btn-sm btn-ghost-primary"
                                    data-email-composer
                                    data-email-person-id="<?= (int) $teacher->getId() ?>"
                                    data-email-address="<?= InputUtils::escapeAttribute($teacher->getEmail()) ?>"
                                    data-email-name="<?= InputUtils::escapeAttribute($teacher->getFullName()) ?>"
                                    data-email-title="<?= InputUtils::escapeAttribute(sprintf(gettext('Email %s'), $teacher->getFullName())) ?>"
                                    title="<?= gettext('Send email from ChurchCRM') ?>: <?= InputUtils::escapeAttribute($teacher->getEmail()) ?>">
                                <i class="fa-solid fa-envelope"></i>
                            </button>
                            <?php elseif ($teacher->getEmail()): ?>
                            <a href="mailto:<?= InputUtils::escapeAttribute($teacher->getEmail()) ?>" class="btn btn-sm btn-ghost-primary" title="<?= InputUtils::escapeAttribute($teacher->getEmail()) ?>" target="_blank" rel="noopener noreferrer">
                                <i class="fa-solid fa-envelope"></i>
                            </a>
                            <?php endif; ?>
                            <?php if ($phoneHref !== ''): ?>
                            <a href="tel:<?= InputUtils::escapeAttribute($phoneHref) ?>" class="btn btn-sm btn-ghost-success" title="<?= InputUtils::escapeAttribute($phone) ?>">
                                <i class="fa-solid fa-phone"></i>
                            </a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- Students Card -->
        <div class="card mb-3">
            <div class="card-header d-flex align-items-center">
                <h5 class="card-title mb-0"><i class="fa-solid fa-users me-2"></i><?= gettext('Students') ?></h5>
                <span class="badge bg-primary-lt text-primary ms-2"><?= $totalStudents ?></span>
                <div class="card-actions dropdown" id="ss-column-picker">
                    <button type="button" class="btn btn-sm btn-ghost-secondary dropdown-toggle" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false">
                        <i class="fa-solid fa-table-columns me-1"></i><?= gettext('Columns') ?>
                    </button>
                    <div class="dropdown-menu dropdown-menu-end">
                        <?php foreach ($rosterColumns as $columnKey => $columnLabel): ?>
                        <label class="dropdown-item">
                            <input type="checkbox" class="form-check-input m-0 me-2 ss-column-toggle" value="<?= $columnKey ?>"<?= in_array($columnKey, $aHiddenColumns, true) ? '' : ' checked' ?>>
                            <?= $columnLabel ?>
                        </label>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <div class="card-body">
                <div class="overflow-visible">
                    <table id="sundayschool" class="table table-hover data-table w-100">
                        <thead>
                            <tr>
                                <th><?= gettext('Name') ?></th>
                                <?php foreach ($rosterColumns as $columnKey => $columnLabel): ?>
                                <th data-column="<?= $columnKey ?>"><?= $columnLabel ?></th>
                                <?php endforeach; ?>
                                <th class="w-1 no-export text-center"><?= gettext('Actions') ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($thisClassChildren as $child):
                                $hideAge = $child['hideAge'];
                                $age     = MiscUtils::formatAge($child['birthMonth'], $child['birthDay'], $child['birthYear']);
                                $inCart  = Cart::hasPerson($child['kidId']);
                                $mobilePhoneHref = MiscUtils::formatPhoneForTel($child['mobilePhone']);
                                $dadPhoneHref = MiscUtils::formatPhoneForTel($child['dadCellPhone']);
                                $momPhoneHref = MiscUtils::formatPhoneForTel($child['momCellPhone']);
                            ?>
                            <tr class="ss-member" data-person-id="<?= (int) $child['kidId'] ?>" data-role="Student">
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <a href="<?= Person::getViewURIForId($child['kidId']) ?>">
                                            <span class="avatar avatar-sm">
                                                <img data-image-entity-type="person" data-image-entity-id="<?= (int) $child['kidId'] ?>"
                                                     alt="<?= InputUtils::escapeAttribute($child['firstName'] . ' ' . $child['LastName']) ?>" />
                                            </span>
                                        </a>
                                        <div>
                                            <a href="<?= Person::getViewURIForId($child['kidId']) ?>">
                                                <strong><?= InputUtils::escapeHTML($child['LastName'] . ', ' . $child['firstName']) ?></strong>
                                            </a>
                                            <?= $birthdayBadge($child['birthdayIn']) ?>
                                        </div>
                                    </div>
                                </td>
                                <td><?= InputUtils::escapeHTML($child['grade'] ?? '') ?></td>
                                <td><?= $hideAge ? '—' : InputUtils::escapeHTML($age) ?></td>
                                <td>
                                    <?php if ($mobilePhoneHref !== ''): ?>
                                    <a href="tel:<?= InputUtils::escapeAttribute($mobilePhoneHref) ?>"><?= InputUtils::escapeHTML($child['mobilePhone']) ?></a>
                                    <?php else: ?>
                                    <span class="text-body-secondary">—</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($child['kidEmail'] && $canEmail): ?>
                                    <button type="button" class="btn btn-sm btn-ghost-primary py-0 px-1"
                                            data-email-composer
                                            data-email-person-id="<?= (int) $child['kidId'] ?>"
                                            data-email-address="<?= InputUtils::escapeAttribute($child['kidEmail']) ?>"
                                            data-email-name="<?= InputUtils::escapeAttribute($child['firstName'] . ' ' . $child['LastName']) ?>"
                                            data-email-title="<?= InputUtils::escapeAttribute(sprintf(gettext('Email %s'), $child['firstName'] . ' ' . $child['LastName'])) ?>"
                                            title="<?= gettext('Send email from ChurchCRM') ?>: <?= InputUtils::escapeAttribute($child['kidEmail']) ?>"><i class="fa-solid fa-envelope"></i></button>
                                    <?php elseif ($child['kidEmail']): ?>
                                    <a href="mailto:<?= InputUtils::escapeAttribute($child['kidEmail']) ?>" target="_blank" rel="noopener noreferrer"><i class="fa-solid fa-envelope text-primary"></i></a>
                                    <?php else: ?>
                                    <span class="text-body-secondary">—</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($child['dadFirstName']): ?>
                                    <a href="<?= Person::getViewURIForId((int) $child['dadId']) ?>">
                                        <?= InputUtils::escapeHTML($child['dadFirstName'] . ' ' . $child['dadLastName']) ?>
                                    </a>
                                    <?php if ($dadPhoneHref !== ''): ?>
                                    <br><small><a href="tel:<?= InputUtils::escapeAttribute($dadPhoneHref) ?>"><?= InputUtils::escapeHTML($child['dadCellPhone']) ?></a></small>
                                    <?php endif; ?>
                                    <?php else: ?>
                                    <span class="text-body-secondary">—</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($child['momFirstName']): ?>
                                    <a href="<?= Person::getViewURIForId((int) $child['momId']) ?>">
                                        <?= InputUtils::escapeHTML($child['momFirstName'] . ' ' . $child['momLastName']) ?>
                                    </a>
                                    <?php if ($momPhoneHref !== ''): ?>
                                    <br><small><a href="tel:<?= InputUtils::escapeAttribute($momPhoneHref) ?>"><?= InputUtils::escapeHTML($child['momCellPhone']) ?></a></small>
                                    <?php endif; ?>
                                    <?php else: ?>
                                    <span class="text-body-secondary">—</span>
                                    <?php endif; ?>
                                </td>
                                <td class="w-1">
                                    <div class="dropdown">
                                        <button class="btn btn-sm btn-ghost-secondary" type="button" data-bs-toggle="dropdown" data-bs-display="static">
                                            <i class="fa-solid fa-ellipsis-vertical"></i>
                                        </button>
                                        <div class="dropdown-menu dropdown-menu-end">
                                            <a class="dropdown-item" href="<?= Person::getViewURIForId($child['kidId']) ?>"><i class="fa-solid fa-eye me-2"></i><?= gettext('View') ?></a>
                                            <?php if (AuthenticationManager::getCurrentUser()->isEditRecordsEnabled()): ?>
                                            <a class="dropdown-item" href="<?= $sRootPath ?>/people/person/<?= $child['kidId'] ?>/edit"><i class="fa-solid fa-pencil me-2"></i><?= gettext('Edit') ?></a>
                                            <?php endif; ?>
                                            <?php if ($child['fam_id']): ?>
                                            <a class="dropdown-item" href="<?= $sRootPath ?>/people/family/<?= (int) $child['fam_id'] ?>"><i class="fa-solid fa-users me-2"></i><?= gettext('View Family') ?></a>
                                            <?php endif; ?>
                                            <button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#studentModal-<?= $child['kidId'] ?>"><i class="fa-solid fa-circle-info me-2"></i><?= gettext('Details') ?></button>
                                            <div class="dropdown-divider"></div>
                                            <button type="button" class="dropdown-item <?= $inCart ? 'RemoveFromCart text-danger' : 'AddToCart' ?>"
                                                data-cart-id="<?= $child['kidId'] ?>" data-cart-type="person"
                                                data-label-add="<?= gettext('Add to Cart') ?>" data-label-remove="<?= gettext('Remove from Cart') ?>">
                                                <i class="<?= $inCart ? 'fa-solid fa-cart-arrow-down' : 'fa-solid fa-cart-plus' ?> me-2"></i>
                                                <span class="cart-label"><?= $inCart ? gettext('Remove from Cart') : gettext('Add to Cart') ?></span>
                                            </button>
                                            <div class="dropdown-divider"></div>
                                            <button type="button" class="dropdown-item text-warning remove-from-class"
                                                data-group-id="<?= $iGroupId ?>" data-person-id="<?= $child['kidId'] ?>"
                                                data-person-name="<?= InputUtils::escapeAttribute($child['firstName'] . ' ' . $child['LastName']) ?>">
                                                <i class="fa-solid fa-user-minus me-2"></i><?= gettext('Remove from Class') ?>
                                            </button>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Student Detail Modals -->
                <?php foreach ($thisClassChildren as $child):
                    $hideAge   = $child['hideAge'];
                    $birthDate = MiscUtils::formatBirthDate($child['birthYear'], $child['birthMonth'], $child['birthDay'], $hideAge);
                    $address   = trim($child['Address1'] . ' ' . $child['Address2'] . ' ' . $child['city'] . ' ' . $child['state'] . ' ' . $child['zip']);
                    $mobilePhoneHref = MiscUtils::formatPhoneForTel($child['mobilePhone']);
                    $homePhoneHref = MiscUtils::formatPhoneForTel($child['homePhone']);
                    $dadPhoneHref = MiscUtils::formatPhoneForTel($child['dadCellPhone']);
                    $momPhoneHref = MiscUtils::formatPhoneForTel($child['momCellPhone']);
                ?>
                <div class="modal fade" id="studentModal-<?= $child['kidId'] ?>" tabindex="-1" aria-hidden="true">
                    <div class="modal-dialog modal-lg">
                        <div class="modal-content">
                            <div class="modal-header">
                                <span class="avatar avatar-md me-2">
                                    <img data-image-entity-type="person" data-image-entity-id="<?= (int) $child['kidId'] ?>"
                                         alt="<?= InputUtils::escapeAttribute($child['firstName'] . ' ' . $child['LastName']) ?>" />
                                </span>
                                <h4 class="modal-title"><?= InputUtils::escapeHTML($child['firstName'] . ' ' . $child['LastName']) ?></h4>
                                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                            </div>
                            <div class="modal-body">
                                <div class="row">
                                    <div class="col-md-6">
                                        <h6 class="mb-3"><i class="fa-solid fa-circle-info me-1"></i> <?= gettext('Student Information') ?></h6>
                                        <dl class="row">
                                            <dt class="col-sm-5"><?= gettext('Birth Date') ?>:</dt>
                                            <dd class="col-sm-7"><?= InputUtils::escapeHTML($birthDate) ?></dd>
                                            <dt class="col-sm-5"><?= gettext('Email') ?>:</dt>
                                            <dd class="col-sm-7"><?= $child['kidEmail'] ? '<a href="mailto:' . InputUtils::escapeAttribute($child['kidEmail']) . '" target="_blank" rel="noopener noreferrer">' . InputUtils::escapeHTML($child['kidEmail']) . '</a>' : '<span class="text-body-secondary">—</span>' ?></dd>
                                            <dt class="col-sm-5"><?= gettext('Mobile') ?>:</dt>
                                            <dd class="col-sm-7"><?= $mobilePhoneHref !== '' ? '<a href="tel:' . InputUtils::escapeAttribute($mobilePhoneHref) . '">' . InputUtils::escapeHTML($child['mobilePhone']) . '</a>' : '<span class="text-body-secondary">—</span>' ?></dd>
                                            <dt class="col-sm-5"><?= gettext('Home Phone') ?>:</dt>
                                            <dd class="col-sm-7"><?= $homePhoneHref !== '' ? '<a href="tel:' . InputUtils::escapeAttribute($homePhoneHref) . '">' . InputUtils::escapeHTML($child['homePhone']) . '</a>' : '<span class="text-body-secondary">—</span>' ?></dd>
                                        </dl>
                                    </div>
                                    <div class="col-md-6">
                                        <h6 class="mb-3"><i class="fa-solid fa-home me-1"></i> <?= gettext('Address') ?></h6>
                                        <address><?= $address ? InputUtils::escapeHTML($address) : '<span class="text-body-secondary">—</span>' ?></address>
                                        <h6 class="mb-3 mt-4"><i class="fa-solid fa-users me-1"></i> <?= gettext('Parents/Guardians') ?></h6>
                                        <?php if ($child['dadFirstName'] || $child['momFirstName']): ?>
                                        <dl class="row">
                                            <?php if ($child['dadFirstName']): ?>
                                            <dt class="col-sm-5"><?= gettext('Father') ?>:</dt>
                                            <dd class="col-sm-7">
                                                <a href="<?= Person::getViewURIForId((int) $child['dadId']) ?>"><?= InputUtils::escapeHTML($child['dadFirstName'] . ' ' . $child['dadLastName']) ?></a>
                                                <?php if ($dadPhoneHref !== ''): ?><br><small><a href="tel:<?= InputUtils::escapeAttribute($dadPhoneHref) ?>"><?= InputUtils::escapeHTML($child['dadCellPhone']) ?></a></small><?php endif; ?>
                                                <?php if ($child['dadEmail']): ?><br><small><a href="mailto:<?= InputUtils::escapeAttribute($child['dadEmail']) ?>" target="_blank" rel="noopener noreferrer"><?= InputUtils::escapeHTML($child['dadEmail']) ?></a><?php if ($canEmail): ?> <button type="button" class="btn btn-sm btn-ghost-primary py-0 px-1" data-email-composer data-email-person-id="<?= (int) $child['dadId'] ?>" data-email-address="<?= InputUtils::escapeAttribute($child['dadEmail']) ?>" data-email-name="<?= InputUtils::escapeAttribute($child['dadFirstName'] . ' ' . $child['dadLastName']) ?>" data-email-title="<?= InputUtils::escapeAttribute(sprintf(gettext('Email %s'), $child['dadFirstName'] . ' ' . $child['dadLastName'])) ?>" title="<?= gettext('Send email from ChurchCRM') ?>"><i class="fa-solid fa-paper-plane"></i></button><?php endif; ?></small><?php endif; ?>
                                            </dd>
                                            <?php endif; ?>
                                            <?php if ($child['momFirstName']): ?>
                                            <dt class="col-sm-5"><?= gettext('Mother') ?>:</dt>
                                            <dd class="col-sm-7">
                                                <a href="<?= Person::getViewURIForId((int) $child['momId']) ?>"><?= InputUtils::escapeHTML($child['momFirstName'] . ' ' . $child['momLastName']) ?></a>
                                                <?php if ($momPhoneHref !== ''): ?><br><small><a href="tel:<?= InputUtils::escapeAttribute($momPhoneHref) ?>"><?= InputUtils::escapeHTML($child['momCellPhone']) ?></a></small><?php endif; ?>
                                                <?php if ($child['momEmail']): ?><br><small><a href="mailto:<?= InputUtils::escapeAttribute($child['momEmail']) ?>" target="_blank" rel="noopener noreferrer"><?= InputUtils::escapeHTML($child['momEmail']) ?></a><?php if ($canEmail): ?> <button type="button" class="btn btn-sm btn-ghost-primary py-0 px-1" data-email-composer data-email-person-id="<?= (int) $child['momId'] ?>" data-email-address="<?= InputUtils::escapeAttribute($child['momEmail']) ?>" data-email-name="<?= InputUtils::escapeAttribute($child['momFirstName'] . ' ' . $child['momLastName']) ?>" data-email-title="<?= InputUtils::escapeAttribute(sprintf(gettext('Email %s'), $child['momFirstName'] . ' ' . $child['momLastName'])) ?>" title="<?= gettext('Send email from ChurchCRM') ?>"><i class="fa-solid fa-paper-plane"></i></button><?php endif; ?></small><?php endif; ?>
                                            </dd>
                                            <?php endif; ?>
                                        </dl>
                                        <?php else: ?>
                                        <span class="text-body-secondary">—</span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                            <div class="modal-footer">
                                <a href="<?= Person::getViewURIForId($child['kidId']) ?>" class="btn btn-primary"><i class="fa-solid fa-user me-1"></i><?= gettext('View Profile') ?></a>
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= gettext('Close') ?></button>
                            </div>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>

    </div>

    <!-- RIGHT COLUMN: About, Properties -->
    <div class="col-lg-4">

        <!-- Birthdays Card -->
        <div class="card mb-3" id="ss-birthdays">
            <div class="card-header">
                <h3 class="card-title m-0"><i class="fa-solid fa-cake-candles me-2"></i><?= gettext('Birthdays') ?></h3>
            </div>
            <div class="card-body p-2">
                <div class="row row-cols-6 g-1" role="tablist">
                    <?php foreach ($monthNames as $month => $monthName): ?>
                    <div class="col" role="presentation">
                        <button type="button" class="nav-link btn btn-sm btn-ghost-secondary flex-column w-100 px-0<?= $month === $currentMonth ? ' active' : '' ?>"
                                data-bs-toggle="tab" data-bs-target="#ss-birthdays-<?= $month ?>" role="tab" aria-selected="<?= $month === $currentMonth ? 'true' : 'false' ?>">
                            <span><?= InputUtils::escapeHTML($monthName) ?></span>
                            <span class="fw-bold"><?= count($birthdaysByMonth[$month]) ?></span>
                        </button>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="tab-content border-top">
                <?php foreach ($birthdaysByMonth as $month => $birthdays):
                    usort($birthdays, static fn (array $a, array $b): int => $a['day'] <=> $b['day']);
                ?>
                <div class="tab-pane<?= $month === $currentMonth ? ' active show' : '' ?>" id="ss-birthdays-<?= $month ?>" role="tabpanel">
                    <?php if (empty($birthdays)): ?>
                    <div class="card-body text-body-secondary"><?= gettext('No Birthdays') ?></div>
                    <?php else: ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($birthdays as $birthday): ?>
                        <a class="list-group-item list-group-item-action d-flex justify-content-between gap-2" href="<?= Person::getViewURIForId($birthday['id']) ?>">
                            <span><?= InputUtils::escapeHTML($birthday['name']) ?></span>
                            <span class="text-body-secondary text-nowrap"><?= InputUtils::escapeHTML($formatDayOfMonth($month, $birthday['day'])) ?></span>
                        </a>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- About Card -->
        <div class="card mb-3">
            <div class="card-header d-flex align-items-center">
                <h3 class="card-title"><i class="fa-solid fa-circle-info me-2"></i><?= gettext('About') ?></h3>
                <a class="btn btn-sm btn-outline-secondary ms-auto" id="fullGroupView" href="<?= $sRootPath ?>/groups/view/<?= $iGroupId ?>">
                    <i class="fa-solid fa-eye me-1"></i><?= gettext('Full Group View') ?>
                </a>
            </div>
            <div class="card-body">
                <?php if ($thisGroup && $thisGroup->getDescription()): ?>
                <p class="text-body-secondary mb-0"><?= InputUtils::escapeHTML($thisGroup->getDescription()) ?></p>
                <?php else: ?>
                <p class="text-body-secondary mb-0"><em><?= gettext('No description set.') ?></em></p>
                <?php endif; ?>
            </div>
            <div class="card-footer">
                <div class="d-flex gap-3">
                    <div>
                        <i class="fa-solid fa-envelope me-1 text-body-secondary"></i>
                        <span class="text-body-secondary"><?= gettext('Email Export') ?>:</span>
                        <?php if ($thisGroup && $thisGroup->isIncludeInEmailExport()): ?>
                        <span class="badge bg-success-lt text-success"><?= gettext('Included') ?></span>
                        <?php else: ?>
                        <span class="badge bg-secondary-lt text-secondary"><?= gettext('Excluded') ?></span>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Assigned Properties Card -->
        <div class="card mb-3">
            <div class="card-header d-flex align-items-center">
                <h3 class="card-title m-0"><i class="fa-solid fa-tags me-1"></i> <?= gettext('Properties') ?></h3>
                <span class="badge bg-primary-lt text-primary ms-2"><?= count($rsAssignedRows) ?></span>
            </div>
            <?php if (empty($rsAssignedRows)): ?>
            <div class="card-body text-center text-body-secondary py-4">
                <i class="fa-solid fa-inbox fa-2x mb-2 d-block"></i>
                <?= gettext('No properties assigned.') ?>
            </div>
            <?php else: ?>
            <div class="list-group list-group-flush">
                <?php foreach ($rsAssignedRows as $aRow): ?>
                <div class="list-group-item<?= $aRow['active'] ? '' : ' d-print-none' ?>">
                    <div class="d-flex align-items-start">
                        <div class="me-auto">
                            <div class="fw-bold"><?= InputUtils::escapeHTML(gettext($aRow['pro_Name'])) ?></div>
                            <?php if (!$aRow['active']): ?>
                            <span class="badge bg-secondary-lt text-secondary"><?= gettext('Inactive') ?></span>
                            <?php endif; ?>
                            <span class="badge bg-secondary-lt text-secondary me-1"><?= InputUtils::escapeHTML($aRow['prt_Name']) ?></span>
                            <?php if (!empty($aRow['r2p_Value'])): ?>
                            <span class="text-body-secondary"><?= InputUtils::escapeHTML($aRow['r2p_Value']) ?></span>
                            <?php endif; ?>
                            <?php if (!empty($aRow['pro_Prompt'])): ?>
                            <div class="text-body-secondary small mt-1"><i class="fa-solid fa-circle-question me-1"></i><?= InputUtils::escapeHTML($aRow['pro_Prompt']) ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <?php if ($bCanManageGroups && !empty($availableProperties)): ?>
            <div class="card-footer">
                <div class="text-body-secondary small">
                    <i class="fa-solid fa-info-circle me-1"></i><?= gettext('Manage properties from the') ?>
                    <a href="<?= $sRootPath ?>/groups/view/<?= $iGroupId ?>"><?= gettext('full group view') ?></a>.
                </div>
            </div>
            <?php endif; ?>
        </div>

        <!-- Group-Specific Properties Card -->
        <?php if ($thisGroup && $thisGroup->getHasSpecialProps() && is_object($groupSpecificProps) && $groupSpecificProps->count() > 0): ?>
        <div class="card mb-3">
            <div class="card-header d-flex align-items-center">
                <h3 class="card-title m-0"><i class="fa-solid fa-sliders me-1"></i> <?= gettext('Member Properties') ?></h3>
                <span class="badge bg-info-lt text-info ms-2"><?= $groupSpecificProps->count() ?></span>
            </div>
            <div class="list-group list-group-flush">
                <?php foreach ($groupSpecificProps as $prop): ?>
                <div class="list-group-item">
                    <div class="fw-bold"><?= InputUtils::escapeHTML($prop->getName()) ?></div>
                    <span class="badge bg-secondary-lt text-secondary me-1"><?= InputUtils::escapeHTML($aPropTypes[$prop->getTypeId()] ?? '') ?></span>
                    <?php if ($prop->getDescription()): ?>
                    <span class="text-body-secondary small"><?= InputUtils::escapeHTML($prop->getDescription()) ?></span>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Events Card -->
        <div class="card mb-3">
            <div class="card-header d-flex align-items-center">
                <h3 class="card-title m-0"><i class="fa-solid fa-calendar me-1"></i> <?= gettext('Events') ?></h3>
                <span class="badge bg-primary-lt text-primary ms-2"><?= count($groupEvents) ?></span>
                <?php if ($todayEvent !== null): ?>
                <a href="<?= $sRootPath ?>/event/checkin/<?= (int) $todayEvent->getId() ?>"
                   class="btn btn-sm btn-success ms-auto">
                    <i class="fa-solid fa-clipboard-check me-1"></i><?= gettext('Take Attendance') ?>
                </a>
                <?php else: ?>
                <button
                    type="button"
                    class="btn btn-sm btn-primary ms-auto"
                    id="quickCreateTodaysEventBtn"
                    data-group-id="<?= (int) $iGroupId ?>"
                    title="<?= gettext("Create today's class event and link it to this class for kiosk check-in") ?>">
                    <i class="fa-solid fa-plus me-1"></i><?= gettext("Create Today's Event") ?>
                </button>
                <?php endif; ?>
            </div>

            <?php if ($todayEvent !== null): ?>
            <!-- Today's event banner -->
            <div class="card-body py-2 border-bottom bg-success-lt">
                <div class="d-flex align-items-center justify-content-between">
                    <div>
                        <i class="fa-solid fa-calendar-check me-1 text-success"></i>
                        <strong><?= InputUtils::escapeHTML($todayEvent->getTitle()) ?></strong>
                        <span class="text-body-secondary ms-2"><?= $todayEvent->getStart() ? $todayEvent->getStart()->format('g:i A') : '' ?></span>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <span class="badge bg-success"><?= $todayEventAttendance ?> <?= gettext('checked in') ?></span>
                        <span class="text-body-secondary small"><?= gettext('of') ?> <?= $totalStudents ?></span>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <?php if (count($groupEvents) === 0): ?>
            <div class="card-body text-center text-body-secondary py-4">
                <i class="fa-solid fa-calendar-xmark mb-2 d-block empty-state-icon"></i>
                <p class="mb-2"><?= gettext('No events linked to this class.') ?></p>
                <p class="small text-body-secondary mb-0">
                    <?= gettext("Use the button above to create today's event in one click. It will be auto-linked to this class so a Kiosk can pull the roster.") ?>
                </p>
            </div>
            <?php else: ?>
            <div class="list-group list-group-flush">
                <?php foreach ($groupEvents as $evt):
                    $isActive  = !$evt->getInActive();
                    $hasKiosk  = isset($kioskEventSet[(int) $evt->getId()]);
                    $startDate = $evt->getStart() ? $evt->getStart()->format('M j, Y') : '';
                    $startTime = $evt->getStart() ? $evt->getStart()->format('g:i A') : '';
                    $eventId   = (int) $evt->getId();
                    $isToday   = $todayEvent !== null && $eventId === (int) $todayEvent->getId();
                ?>
                <div class="list-group-item<?= $isToday ? ' bg-success-lt' : '' ?>">
                    <div class="d-flex align-items-center gap-2">
                        <div class="me-auto">
                            <a href="<?= $sRootPath ?>/event/view/<?= $eventId ?>" class="fw-bold text-reset">
                                <?= InputUtils::escapeHTML($evt->getTitle()) ?>
                            </a>
                            <?php if ($startDate): ?>
                            <div>
                                <span class="text-body-secondary small"><?= InputUtils::escapeHTML($startDate) ?></span>
                                <span class="text-body-secondary small ms-1"><?= InputUtils::escapeHTML($startTime) ?></span>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php if ($hasKiosk): ?>
                        <span class="badge bg-success-lt text-success" title="<?= gettext('Kiosk Enabled') ?>">
                            <i class="fa-solid fa-tablet me-1"></i><?= gettext('Kiosk') ?>
                        </span>
                        <?php endif; ?>
                        <?php if (!$isActive): ?>
                        <span class="badge bg-secondary-lt"><?= gettext('Inactive') ?></span>
                        <?php endif; ?>
                        <?php if ($isActive): ?>
                        <a href="<?= $sRootPath ?>/event/checkin/<?= $eventId ?>"
                           class="btn btn-sm btn-outline-primary"
                           title="<?= gettext('Take Attendance') ?>">
                            <i class="fa-solid fa-clipboard-check me-1"></i><?= gettext('Check-in') ?>
                        </a>
                        <?php endif; ?>
                        <a href="<?= $sRootPath ?>/event/editor/<?= $eventId ?>"
                           class="btn btn-sm btn-ghost-secondary"
                           title="<?= gettext('Edit Event') ?>">
                            <i class="fa-solid fa-pencil"></i>
                        </a>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>

    </div>
</div>

<script nonce="<?= SystemURLs::getCSPNonce() ?>">
    window.CRM.currentGroup = <?= (int) $iGroupId ?>;
    window.CRM.currentGroupName = <?= InputUtils::jsonEncodeForScript($iGroupName) ?>;
</script>
<script src="<?= SystemURLs::assetVersioned('/skin/js/sundayschool-actions.js') ?>"></script>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/groups-sundayschool-class-view.min.js') ?>"></script>
<?php if ($canEmail): ?>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/email-composer.min.js') ?>" defer nonce="<?= SystemURLs::getCSPNonce() ?>"></script>
<?php endif; ?>

<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
