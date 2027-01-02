<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InputUtils;

include SystemURLs::getDocumentRoot() . '/Include/Header.php';

$root = SystemURLs::getRootPath();
$canBackUp = AuthenticationManager::getCurrentUser()->isBackupRestoreEnabled();
$state = $demoLoaded ? 'demo' : ($hasExistingData ? 'data' : 'new');

$steps = [
    ['id' => 'stepChurch', 'done' => !$needsChurchSetup, 'title' => gettext('Add your church information'),
        'why' => gettext('Your church name, address and contact details print on reports, giving statements and emails.'),
        'buttons' => [[gettext('Church Information'), '/admin/system/church-info', 'id="startChurchSetup"']]],
    ['id' => 'stepLocalization', 'title' => gettext('Check language and formats'),
        'why' => gettext('Dates, phone numbers and amounts are shown in these formats. Spreadsheet amounts always use a dot, like 12.50.'),
        'buttons' => [[gettext('Localization & Formats'), '/admin/system/localization']]],
    ['id' => 'stepImportFields', 'title' => gettext('Get ready to import'),
        'why' => gettext('Bringing a spreadsheet? If it has extra columns, like a background check date, add a matching field first so that info comes along. No spreadsheet? Skip this.'),
        'buttons' => [[gettext('Person Custom Fields'), '/admin/people/custom-fields'], [gettext('Family Custom Fields'), '/admin/people/family-custom-fields'], [gettext('Properties'), '/people/properties/p']]],
    ['id' => 'setupChoiceImport', 'done' => $hasExistingData, 'title' => gettext('Add your people'),
        'why' => gettext('Import your member list from a spreadsheet or another system, or add families by hand.'),
        'buttons' => [[gettext('Import Data'), '/admin/import'], [gettext('Add New Family'), '/people/family/new']]],
    ['id' => 'stepTeam', 'done' => $hasTeam, 'title' => gettext('Invite your team'),
        'why' => gettext('Give each person their own sign-in, so everyone sees only what they need. Add your own email so you can reset your password.'),
        'buttons' => [[gettext('Users'), '/admin/system/users'], [gettext('Edit my details'), $adminContactUrl]]],
    ...($canBackUp ? [['id' => 'stepBackup', 'title' => gettext('Make a backup'),
        'why' => gettext('Save a copy of everything you entered somewhere safe, like your computer or a cloud drive.'),
        'buttons' => [[gettext('Backup'), '/admin/system/backup']]]] : []),
];

$tuning = array_values(array_filter([
    ['id' => 'guideClassifications', 'title' => gettext('Labels for people and families'),
        'why' => gettext('Rename or add the labels people are sorted by, such as Member, Visitor or Grandparent.'),
        'buttons' => [[gettext('Classifications'), '/admin/system/options?mode=classes'], [gettext('Family Roles'), '/admin/system/options?mode=famroles']]],
    ['id' => 'guideGroupTypes', 'title' => gettext('Group and event types'),
        'why' => gettext('Sort groups by kind, and choose the kinds of events you take attendance at.'),
        'buttons' => [[gettext('Group Types'), '/admin/system/options?mode=grptypes'], ...($eventsEnabled ? [[gettext('Event Types'), '/event/types']] : [])]],
    $financeEnabled ? ['id' => 'guideFinance', 'title' => gettext('Giving'),
        'why' => gettext('Add your donation funds before you record the first gift.'),
        'buttons' => [...(AuthenticationManager::getCurrentUser()->isFinanceEnabled() ? [[gettext('Donation Funds'), '/finance/funds']] : []), [gettext('Finance Settings'), '/admin/finance']]] : null,
    ['id' => 'guidePlugins', 'title' => gettext('Plugins'),
        'why' => gettext('Add optional features, like email or payment tools, by turning plugins on or off.'),
        'buttons' => [[gettext('Plugin Management'), '/plugins/management']]],
]));

$nextStep = null;
foreach ($steps as $i => $step) {
    if (isset($step['done']) && !$step['done']) {
        $nextStep = $i;
        break;
    }
}

$renderButtons = function (array $buttons, bool $next = false) use ($root): void {
    foreach ($buttons as $button) {
        [$label, $path] = $button;
        $idAttribute = $button[2] ?? '';
        ?>
        <a href="<?= InputUtils::escapeAttribute($root . $path) ?>"
           class="btn <?= $next ? 'btn-primary' : 'btn-outline-primary' ?>"
           <?= $idAttribute ?>><?= InputUtils::escapeHTML($label) ?></a>
        <?php
    }
};
?>

<div class="container-fluid">
    <div id="setupState" data-state="<?= $state ?>">
        <?php if ($state === 'demo'): ?>
            <div class="card border-warning" id="setupChoiceDemo">
                <div class="card-status-start bg-warning"></div>
                <div class="card-body">
                    <div class="d-flex align-items-center mb-3"><span class="avatar bg-warning text-white me-3"><i class="fa-solid fa-flask"></i></span><h3 class="card-title mb-0"><?= gettext("You're exploring demo data") ?></h3></div>
                    <p class="text-secondary"><?= gettext('Everything here is sample data, so click around, add and delete freely.') ?> <?= gettext('Want to build on it? The steps below work with the demo data too.') ?>
                        <?php if ($windowOpen): ?><?= gettext('Or Start Fresh to clear it and set up your own church from scratch.') ?><?php endif; ?></p>
                        <?php if ($givingIncomplete): ?>
                            <div class="alert alert-danger" role="alert" id="demoGivingFailed">
                                <?= gettext('Import failed. Please try again.') ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($demoPortalSignIn): ?>
                            <p class="text-secondary"><?= gettext('To see what members see, open the Member Portal and sign in as a demo member. That signs you out of this account.') ?></p>
                        <?php endif; ?>
                    <div class="btn-list">
                        <?php if ($givingIncomplete): ?>
                            <button type="button" class="btn btn-danger" id="retryDemoGiving"><?= gettext('Retry') ?></button>
                        <?php endif; ?>
                        <a href="<?= InputUtils::escapeAttribute($dashboardUrl) ?>" class="btn btn-primary" id="keepExploring"><?= gettext('Keep exploring') ?></a>
                        <?php if ($demoPortalSignIn): ?>
                            <a href="<?= $root ?>/portal/login" class="btn btn-outline-primary" id="tryMemberPortal"><?= gettext('Open the Member Portal') ?></a>
                        <?php endif; ?>
                        <?php if ($windowOpen): ?>
                            <button type="button" class="btn btn-outline-danger js-start-fresh"><?= gettext('Start Fresh') ?></button>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php elseif ($state === 'data'): ?>
            <div class="card">
                <div class="card-status-start bg-success"></div>
                <div class="card-body">
                    <div class="d-flex align-items-center mb-3"><span class="avatar bg-success text-white me-3"><i class="fa-solid fa-database"></i></span><h3 class="card-title mb-0"><?= gettext('Your church data is here') ?></h3></div>
                    <p class="text-secondary mb-0">
                        <?= InputUtils::escapeHTML(sprintf(gettext('ChurchCRM already has %1$d people in %2$d families. If you restored a backup, your settings came with it, so many steps below may already be done. Look them over, then finish setup.'), $personCount, $familyCount)) ?>
                    </p>
                </div>
            </div>
        <?php else: ?>
            <h3 class="mb-3"><?= gettext('Welcome to your new ChurchCRM. What would you like to do first?') ?></h3>
            <div class="row row-cards">
                <div class="col-md-6">
                    <div class="card h-100" id="setupChoiceDemo">
                        <div class="card-body d-flex flex-column">
                            <div class="d-flex align-items-center mb-3"><span class="avatar bg-success text-white me-3"><i class="fa-solid fa-flask"></i></span><h3 class="card-title mb-0"><?= gettext('Just trying it out?') ?></h3></div>
                            <p class="text-secondary"><?= gettext('Load sample families, groups and giving to click around. Clear it with one button when you are done.') ?></p>
                            <div class="mt-auto">
                                <button type="button" id="importDemoDataSetup" class="btn btn-success"
                                        data-success-url="<?= InputUtils::escapeAttribute($dashboardUrl) ?>"
                                        data-has-existing-data="false"
                                        data-person-count="<?= (int) $personCount ?>"
                                        data-family-count="<?= (int) $familyCount ?>">
                                    <?= gettext('Load demo data') ?>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
                <?php if ($canBackUp): ?>
                <div class="col-md-6">
                    <div class="card h-100" id="setupChoiceRestore">
                        <div class="card-body d-flex flex-column">
                            <div class="d-flex align-items-center mb-3"><span class="avatar bg-primary text-white me-3"><i class="fa-solid fa-clock-rotate-left"></i></span><h3 class="card-title mb-0"><?= gettext('Restore a Backup') ?></h3></div>
                            <p class="text-secondary"><?= gettext('Coming from another ChurchCRM server?') ?> <?= gettext('Bring your backup file and ChurchCRM will upgrade it to the current version.') ?></p>
                            <div class="mt-auto">
                                <a href="<?= $root ?>/admin/system/restore" class="btn btn-primary" id="restoreBackupSetup"><?= gettext('Restore Database') ?></a>
                                <?php if ($canMoveFromChurchInfo): ?>
                                    <div class="text-secondary small mt-3" id="setupChoiceChurchInfo">
                                        <?= gettext('Coming from ChurchInfo 1.2.14 or newer?') ?>
                                        <a href="<?= $root ?>/admin/system/restore?context=churchinfo" id="moveFromChurchInfo"><?= gettext('Move from ChurchInfo') ?></a>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>

        <div class="card mt-4" id="setupSteps">
            <div class="card-header">
                <span class="avatar bg-primary text-white me-3"><i class="fa-solid fa-list-check"></i></span>
                <div>
                    <h3 class="card-title"><?= gettext('Get ChurchCRM running') ?></h3>
                    <div class="card-subtitle"><?= gettext('Take your time. You can come back here anytime from Admin › Set Up Your Data.') ?></div>
                </div>
            </div>
            <div class="list-group list-group-flush">
                <?php foreach ($steps as $i => $step):
                    $done = !empty($step['done']);
                    ?>
                    <div class="list-group-item py-3" id="<?= InputUtils::escapeAttribute($step['id']) ?>" data-done="<?= $done ? 'true' : 'false' ?>">
                        <div class="row align-items-center g-3">
                            <div class="col-auto">
                                <?php if ($done): ?>
                                    <span class="avatar avatar-sm bg-success text-white"><i class="fa-solid fa-check"></i><span class="visually-hidden"><?= gettext('Done') ?></span></span>
                                <?php else: ?>
                                    <span class="avatar avatar-sm bg-transparent border border-primary text-primary"><?= $i + 1 ?></span>
                                <?php endif; ?>
                            </div>
                            <div class="col">
                                <div class="fw-medium"><?= InputUtils::escapeHTML($step['title']) ?></div>
                                <div class="text-secondary"><?= InputUtils::escapeHTML($step['why']) ?></div>
                            </div>
                            <div class="col-12 col-lg-auto">
                                <div class="btn-list"><?php $renderButtons($step['buttons'], $i === $nextStep); ?></div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="card mt-4" id="setupGuidance">
            <div class="card-header">
                <span class="avatar bg-secondary text-white me-3"><i class="fa-solid fa-sliders"></i></span>
                <div>
                    <h3 class="card-title"><?= gettext('Customize as you go') ?> <span class="badge bg-secondary-lt ms-1"><?= gettext('Optional') ?></span></h3>
                    <div class="card-subtitle"><?= gettext('None of these are needed to start. After a few weeks of use you will know what to change, and each one can change at any time.') ?></div>
                </div>
            </div>
            <div class="list-group list-group-flush">
                <?php foreach ($tuning as $item): ?>
                    <div class="list-group-item py-3" id="<?= InputUtils::escapeAttribute($item['id']) ?>">
                        <div class="row align-items-center g-3">
                            <div class="col">
                                <div class="fw-medium"><?= InputUtils::escapeHTML($item['title']) ?></div>
                                <div class="text-secondary"><?= InputUtils::escapeHTML($item['why']) ?></div>
                            </div>
                            <div class="col-12 col-lg-auto">
                                <div class="btn-list"><?php $renderButtons($item['buttons']); ?></div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
</div>

<script src="<?= SystemURLs::assetVersioned('/skin/v2/demo-import.min.js') ?>"></script>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/admin-setup.min.js') ?>"></script>

<?php include SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
