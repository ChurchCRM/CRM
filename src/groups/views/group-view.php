<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

// Available properties for the "Assign" dropdown (only admin)
$availableProperties = [];
if ($bCanManageGroups) {
    foreach ($allGroupPropertyDefs as $propDefObj) {
        if (!in_array($propDefObj->getProId(), $rsAssignedPropertyIds, true)) {
            $availableProperties[] = [
                'pro_ID'          => $propDefObj->getProId(),
                'pro_Name'        => gettext($propDefObj->getProName()),
                'pro_Prompt'      => (string) $propDefObj->getProPrompt(),
                'pro_Description' => (string) $propDefObj->getProDescription(),
            ];
        }
    }
}

/**
 * Volunteer v2 (D19): the one attribute-string this file needs more than once.
 *
 * `disabled` alone greys a control but still lets a screen reader announce it as
 * something to press, and neither says WHY — so all three go together everywhere a
 * managed group's Edit or Delete is rendered.
 */
$sManagedTitle = $bIsMinistryPool
    ? InputUtils::escapeAttribute(sprintf(
        gettext('Managed from the %s ministry'),
        $sMinistryName
    ))
    : '';
?>

<?php if ($bIsMinistryPool): ?>
<div class="alert alert-info d-flex align-items-center" role="alert" id="group-ministry-pool-note">
    <i class="fa-solid fa-circle-info me-2"></i>
    <div>
        <?= sprintf(
            gettext('This group is the volunteer pool of %s. It is managed from that ministry.'),
            '<strong>' . InputUtils::escapeHTML($sMinistryName) . '</strong>'
        ) ?>
        <a href="<?= $sRootPath ?>/ministries/<?= (int) $iMinistryId ?>" class="alert-link ms-1">
            <?= gettext('Open the ministry') ?>
        </a>
    </div>
</div>
<?php endif; ?>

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
    <div class="col-6 col-lg-3">
        <div class="card card-sm">
            <div class="card-body">
                <div class="row align-items-center">
                    <div class="col-auto">
                        <span class="bg-primary text-white avatar rounded-circle">
                            <i class="fa-solid fa-layer-group icon"></i>
                        </span>
                    </div>
                    <div class="col">
                        <div class="fw-medium"><?= InputUtils::escapeHTML($sGroupType) ?></div>
                        <div class="text-body-secondary"><?= gettext('Group Type') ?></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card card-sm">
            <div class="card-body">
                <div class="row align-items-center">
                    <div class="col-auto">
                        <span class="bg-info text-white avatar rounded-circle">
                            <i class="fa-solid fa-user-tag icon"></i>
                        </span>
                    </div>
                    <div class="col">
                        <div class="fw-medium"><?= $defaultRole !== null ? InputUtils::escapeHTML($defaultRole->getOptionName()) : gettext('None') ?></div>
                        <div class="text-body-secondary"><?= gettext('Default Role') ?></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card card-sm">
            <div class="card-body">
                <div class="row align-items-center">
                    <div class="col-auto">
                        <span class="bg-success text-white avatar rounded-circle">
                            <i class="fa-solid fa-users icon"></i>
                        </span>
                    </div>
                    <div class="col">
                        <div class="fw-medium"><span id="iTotalMembers">0</span></div>
                        <div class="text-body-secondary"><?= gettext('Members') ?></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-lg-3">
        <div class="card card-sm">
            <div class="card-body">
                <div class="row align-items-center">
                    <div class="col-auto">
                        <?php if ($thisGroup->isActive()): ?>
                        <span class="bg-success text-white avatar rounded-circle"><i class="fa-solid fa-circle-check icon"></i></span>
                        <?php else: ?>
                        <span class="bg-danger text-white avatar rounded-circle"><i class="fa-solid fa-circle-xmark icon"></i></span>
                        <?php endif; ?>
                    </div>
                    <div class="col">
                        <div class="fw-medium">
                            <?php if ($thisGroup->isActive()): ?>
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

<div class="row">
    <!-- LEFT COLUMN: Actions, Members -->
    <div class="col-lg-8">
        <!-- Action Toolbar (ghost buttons, family-view pattern) -->
        <div id="group-view-toolbar" class="d-flex align-items-center mb-3 gap-2 flex-wrap d-print-none">
            <?php if ($bCanManageGroups && $bIsMinistryPool): ?>
            <!-- Rendered, not hidden: the control staying where it was is what tells a
                 returning coordinator the capability moved rather than vanished. -->
            <span class="btn btn-ghost-primary disabled" aria-disabled="true"
                  id="group-edit-disabled" title="<?= $sManagedTitle ?>">
                <i class="fa-solid fa-pen me-1"></i><?= gettext('Edit') ?>
            </span>
            <?php elseif ($bCanManageGroups): ?>
            <a class="btn btn-ghost-primary" href="<?= $sRootPath ?>/groups/editor/<?= $iGroupID ?>">
                <i class="fa-solid fa-pen me-1"></i><?= gettext('Edit') ?>
            </a>
            <?php endif; ?>
            <?php if ($bCanManageGroups): ?>
            <div class="dropdown">
                <button class="btn btn-ghost-secondary dropdown-toggle" data-bs-toggle="dropdown" data-bs-display="static" id="groupReportsDropdownBtn">
                    <i class="fa-solid fa-print me-1"></i><?= gettext('Reports') ?>
                </button>
                <div class="dropdown-menu">
                    <a class="dropdown-item" id="reportPhotoBook" href="<?= $sRootPath ?>/groups/reports/photo-book?GroupID=<?= (int) $iGroupID ?>" target="_blank" rel="noopener">
                        <i class="fa-solid fa-book me-2"></i><?= gettext('Photo Book') ?>
                    </a>
                    <form method="POST" action="<?= $sRootPath ?>/groups/reports">
                        <input type="hidden" name="GroupID" value="<?= (int) $iGroupID ?>">
                        <button type="submit" class="dropdown-item" id="reportGroupDirectory">
                            <i class="fa-solid fa-address-book me-2"></i><?= gettext('Group Directory') ?>
                        </button>
                    </form>
                </div>
            </div>
            <?php endif; ?>
            <div class="dropdown">
                <button class="btn btn-ghost-success dropdown-toggle" data-bs-toggle="dropdown" data-bs-display="static">
                    <i class="fa-solid fa-cart-plus me-1"></i><?= gettext('Cart') ?>
                </button>
                <div class="dropdown-menu" id="addToCartMenu">
                    <a class="dropdown-item" id="addAllToCart" href="#">
                        <i class="fa-solid fa-users me-2"></i><?= gettext('All Members') ?>
                    </a>
                    <div class="dropdown-divider" id="cartRoleDivider"></div>
                    <!-- Role-specific cart items injected by JS -->
                </div>
            </div>
            <a class="btn btn-ghost-info" href="<?= $sRootPath ?>/people/map?groupId=<?= $iGroupID ?>">
                <i class="fa-solid fa-map-location-dot me-1"></i><?= gettext('Map') ?>
            </a>
            <?php if ($thisGroup->isSundaySchool()): ?>
            <a class="btn btn-ghost-warning" href="<?= $sRootPath ?>/groups/sundayschool/class/<?= $iGroupID ?>">
                <i class="fa-solid fa-chalkboard-user me-1"></i><?= gettext('Sunday School') ?>
            </a>
            <?php endif; ?>
            <?php if ($bEmailEnabled): ?>
            <button type="button" class="btn btn-ghost-secondary"
                    data-email-composer
                    data-email-endpoint="groups/<?= (int) $iGroupID ?>/emails"
                    data-email-title="<?= InputUtils::escapeAttribute(gettext('Email') . ' ' . $thisGroup->getName()) ?>">
                <i class="fa-solid fa-paper-plane me-1"></i><?= gettext('Email') ?>
            </button>
            <?php endif; ?>
            <div class="dropdown">
                <button class="btn btn-ghost-secondary dropdown-toggle" data-bs-toggle="dropdown" data-bs-display="static" id="textDropdownBtn">
                    <i class="fa-solid fa-mobile-screen me-1"></i><?= gettext('Text') ?>
                </button>
                <div class="dropdown-menu" id="textDropdownMenu">
                    <div class="text-center py-2 text-body-secondary"><i class="fa-solid fa-spinner fa-spin me-1"></i><?= gettext('Loading...') ?></div>
                </div>
            </div>
            <?php if ($bCanManageGroups): ?>
            <div class="dropdown ms-auto">
                <button class="btn btn-ghost-secondary dropdown-toggle" data-bs-toggle="dropdown" data-bs-display="static">
                    <i class="fa-solid fa-ellipsis-vertical me-1"></i><?= gettext('Actions') ?>
                </button>
                <div class="dropdown-menu dropdown-menu-end">
                    <?php if ($thisGroup->getHasSpecialProps()): ?>
                    <a class="dropdown-item" href="<?= $sRootPath ?>/groups/<?= $iGroupID ?>/properties/form">
                        <i class="fa-solid fa-rectangle-list me-2"></i><?= gettext('Edit Member Properties Form') ?>
                    </a>
                    <div class="dropdown-divider"></div>
                    <?php endif; ?>
                    <h6 class="dropdown-header"><?= gettext('Copy to Group') ?></h6>
                    <?php if ($aTeacherLink === null): ?>
                    <a class="dropdown-item copy-role-to-group" data-role-id="" href="#"><i class="fa-solid fa-users me-2"></i><?= gettext('All Members') ?></a>
                    <?php endif; ?>
                    <div id="copyRoleItems"></div>
                    <div class="dropdown-divider"></div>
                    <h6 class="dropdown-header"><?= gettext('Move to Group') ?></h6>
                    <?php if ($aTeacherLink === null): ?>
                    <a class="dropdown-item move-role-to-group" data-role-id="" href="#"><i class="fa-solid fa-users me-2"></i><?= gettext('All Members') ?></a>
                    <?php endif; ?>
                    <div id="moveRoleItems"></div>
                    <div class="dropdown-divider"></div>
                    <h6 class="dropdown-header"><?= gettext('Settings') ?></h6>
                    <a class="dropdown-item" id="toggleGroupActive" href="#">
                        <i class="fa-solid fa-power-off me-2"></i><?= $thisGroup->isActive() ? gettext('Set Inactive') : gettext('Set Active') ?>
                    </a>
                    <a class="dropdown-item" id="toggleGroupEmailExport" href="#">
                        <i class="fa-solid fa-envelope me-2"></i><?= $thisGroup->isIncludeInEmailExport() ? gettext('Exclude from Email Export') : gettext('Include in Email Export') ?>
                    </a>
                    <div class="dropdown-divider"></div>
                    <button class="dropdown-item text-danger" id="deleteGroupButton"
                            <?= $bIsMinistryPool ? 'disabled aria-disabled="true" title="' . $sManagedTitle . '"' : '' ?>>
                        <i class="fa-solid fa-trash me-2"></i><?= gettext('Delete Group') ?>
                    </button>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <!-- Group Members Card -->
        <div class="card mb-3">
            <div class="card-header d-flex align-items-center">
                <h3 class="card-title m-0"><i class="fa-solid fa-users me-1"></i> <?= gettext('Members') ?></h3>
                <span class="badge bg-primary-lt text-primary ms-2" id="memberCountBadge">0</span>
            </div>
            <div class="card-body">
                <!-- Role pill filters (built dynamically by JS) -->
                <ul class="nav nav-pills mb-3" id="role-pills"></ul>

                <!-- Add member -->
                <?php if ($bCanManageGroups): ?>
                <div class="row mb-3">
                    <label for="addGroupMember" class="col-auto col-form-label"><?= gettext('Add Member') ?>:</label>
                    <div class="col-md-5">
                        <select id="addGroupMember" class="form-select personSearch" name="addGroupMember"></select>
                    </div>
                </div>
                <?php endif; ?>

                <?php if ($bCanManageGroups): ?>
                <div class="d-none" id="bulkRoleBar">
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                        <button type="button" class="btn btn-sm btn-primary" id="bulkChangeRole">
                            <i class="fa-solid fa-user-tag me-1"></i><?= gettext('Change Role') ?>
                            <span class="badge bg-white text-primary ms-1" id="bulkSelectedCount">0</span>
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-secondary" id="bulkClearSelection">
                            <?= gettext('Clear selection') ?>
                        </button>
                    </div>
                </div>
                <?php endif; ?>

                <!-- DataTable -->
                <div class="overflow-visible">
                    <table class="table table-hover table-vcenter table-sm" id="membersTable"></table>
                </div>
            </div>
            </div>
    </div>

    <!-- RIGHT COLUMN: Info, Properties -->
    <div class="col-lg-4">

        <!-- Group Info Card -->
        <div class="card mb-3">
            <div class="card-header">
                <h3 class="card-title"><i class="fa-solid fa-circle-info me-2"></i><?= gettext('About') ?></h3>
            </div>
            <div class="card-body">
                <?php if ($thisGroup->getDescription()): ?>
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
                        <?php if ($thisGroup->isIncludeInEmailExport()): ?>
                        <span class="badge bg-success-lt text-success"><?= gettext('Included') ?></span>
                        <?php else: ?>
                        <span class="badge bg-secondary-lt text-secondary"><?= gettext('Excluded') ?></span>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Assigned Properties Card -->
        <div class="card mb-3" id="group-properties-card">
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
                            <div class="text-body-secondary small mt-1">
                                <i class="fa-solid fa-circle-question me-1"></i><?= InputUtils::escapeHTML($aRow['pro_Prompt']) ?>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php if ($bCanManageGroups): ?>
                        <div class="d-flex gap-1">
                            <?php if ($aRow['active'] && $aRow['pro_Prompt'] !== ''): ?>
                            <button class="btn btn-sm btn-ghost-secondary edit-group-property-btn"
                                data-pro-id="<?= (int) $aRow['pro_ID'] ?>"
                                data-pro-prompt="<?= InputUtils::escapeAttribute($aRow['pro_Prompt']) ?>"
                                data-pro-value="<?= InputUtils::escapeAttribute($aRow['r2p_Value']) ?>"
                                title="<?= gettext('Edit Value') ?>">
                                <i class="fa-solid fa-pen"></i>
                            </button>
                            <?php endif; ?>
                            <button class="btn btn-sm btn-ghost-danger remove-group-property-btn"
                                data-pro-id="<?= (int) $aRow['pro_ID'] ?>"
                                data-pro-name="<?= InputUtils::escapeAttribute(gettext($aRow['pro_Name'])) ?>"
                                title="<?= gettext('Remove') ?>">
                                <i class="fa-solid fa-xmark"></i>
                            </button>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <?php if ($bCanManageGroups && !empty($availableProperties)): ?>
            <div class="card-footer">
                <div class="d-flex gap-2 align-items-center">
                    <select id="group-property-select" class="form-select form-select-sm">
                        <?php foreach ($availableProperties as $prop): ?>
                        <option value="<?= (int) $prop['pro_ID'] ?>"
                            data-prompt="<?= InputUtils::escapeAttribute($prop['pro_Prompt'] ?? '') ?>"
                            data-description="<?= InputUtils::escapeAttribute($prop['pro_Description'] ?? '') ?>">
                            <?= InputUtils::escapeHTML(gettext($prop['pro_Name'])) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <button id="assign-group-property-btn" class="btn btn-sm btn-primary">
                        <i class="fa-solid fa-plus me-1"></i><?= gettext('Assign') ?>
                    </button>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <!-- Group-Specific Properties Card (groupprop_master) -->
        <?php if ($thisGroup->getHasSpecialProps()): ?>
        <div class="card mb-3">
            <div class="card-header d-flex align-items-center">
                <h3 class="card-title m-0"><i class="fa-solid fa-sliders me-1"></i> <?= gettext('Member Properties') ?></h3>
                <span class="badge bg-info-lt text-info ms-2"><?= $groupSpecificProps->count() ?></span>
                <?php if ($bCanManageGroups): ?>
                <a href="<?= $sRootPath ?>/groups/<?= $iGroupID ?>/properties/form" class="btn btn-sm btn-ghost-secondary ms-auto" title="<?= gettext('Edit Form') ?>">
                    <i class="fa-solid fa-pen"></i>
                </a>
                <?php endif; ?>
            </div>
            <?php if ($groupSpecificProps->count() === 0): ?>
            <div class="card-body text-center text-body-secondary py-4">
                <i class="fa-solid fa-inbox fa-2x mb-2 d-block"></i>
                <?= gettext('No member properties defined.') ?>
            </div>
            <?php else: ?>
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
            <?php endif; ?>
        </div>
        <?php endif; ?>

    </div>
</div>

<script nonce="<?= SystemURLs::getCSPNonce() ?>">
    window.CRM.currentGroup      = <?= (int) $iGroupID ?>;
    window.CRM.currentGroupName  = <?= InputUtils::jsonEncodeForScript($thisGroup->getName()) ?>;
    window.CRM.groupIsActive     = <?= $thisGroup->isActive() ? 'true' : 'false' ?>;
    window.CRM.groupEmailExport  = <?= $thisGroup->isIncludeInEmailExport() ? 'true' : 'false' ?>;
    window.CRM.groupPhoneNumbers = <?= InputUtils::jsonEncodeForScript($sPhoneLink) ?>;
    window.CRM.groupLockedRoleId = <?= InputUtils::jsonEncodeForScript($aTeacherLink['teacherRoleId'] ?? null) ?>;
</script>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/groups-group-view.min.js') ?>"></script>
<?php if ($bEmailEnabled): ?>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/email-composer.min.js') ?>" defer nonce="<?= SystemURLs::getCSPNonce() ?>"></script>
<?php endif; ?>

<?php
require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
