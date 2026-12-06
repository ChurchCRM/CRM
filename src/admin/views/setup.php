<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InputUtils;

include SystemURLs::getDocumentRoot() . '/Include/Header.php';

?>

<div class="container-fluid">
    <div class="row row-cards">
        <div class="col-md-4">
            <div class="card h-100 <?= $demoLoaded ? 'border-warning' : 'border-success' ?>" id="setupChoiceDemo">
                <div class="card-body d-flex flex-column">
                    <?php if ($demoLoaded): ?>
                        <h3 class="card-title"><?= gettext("You're exploring demo data") ?></h3>
                        <p class="text-secondary"><?= gettext('Everything here is sample data. When you are ready to use ChurchCRM for your church, start fresh: it erases the demo data and every setting so you can begin with your own.') ?></p>
                        <div class="btn-list mt-auto">
                            <a href="<?= InputUtils::escapeAttribute($dashboardUrl) ?>" class="btn btn-primary" id="keepExploring"><?= gettext('Keep exploring') ?></a>
                            <?php if ($windowOpen): ?>
                                <button type="button" class="btn btn-outline-danger js-start-fresh"><?= gettext('Start Fresh') ?></button>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <h3 class="card-title"><?= gettext('Explore with Demo Data') ?></h3>
                        <p class="text-secondary"><?= gettext('Load sample families, people, groups, events, volunteer ministries and giving records. The safest way to learn ChurchCRM before committing your real data.') ?></p>
                        <div class="mt-auto">
                            <button type="button" id="importDemoDataSetup" class="btn btn-success"
                                    data-success-url="<?= InputUtils::escapeAttribute($dashboardUrl) ?>"
                                    data-has-existing-data="<?= $hasExistingData ? 'true' : 'false' ?>"
                                    data-person-count="<?= (int) $personCount ?>"
                                    data-family-count="<?= (int) $familyCount ?>">
                                <?= gettext('Load demo data') ?>
                            </button>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php if ($demoLoaded || $needsChurchSetup): ?>
        <div class="col-md-4">
            <div class="card h-100" id="setupChoiceChurch">
                <div class="card-body d-flex flex-column">
                    <h3 class="card-title"><?= gettext('Set Up Your Church') ?></h3>
                    <?php if ($demoLoaded): ?>
                        <p class="text-secondary mb-0"><?= gettext('Start fresh first, then set up ChurchCRM with your own church information.') ?></p>
                    <?php else: ?>
                        <p class="text-secondary"><?= gettext('Enter your church information, add your people, and invite your team.') ?></p>
                        <div class="mt-auto">
                            <a href="<?= SystemURLs::getRootPath() ?>/admin/system/church-info" class="btn btn-primary" id="startChurchSetup"><?= gettext('Start setup') ?></a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php else: ?>
        <div class="col-md-4">
            <div class="card h-100" id="setupChoiceImport">
                <div class="card-body d-flex flex-column">
                    <h3 class="card-title"><?= gettext('Add Your Data') ?></h3>
                    <p class="text-secondary"><?= gettext('Import data from external sources') ?></p>
                    <div class="mt-auto">
                        <a href="<?= SystemURLs::getRootPath() ?>/admin/import" class="btn btn-primary"><?= gettext('Import Data') ?></a>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <div class="col-md-4">
            <div class="card h-100" id="setupChoiceRestore">
                <div class="card-body d-flex flex-column">
                    <h3 class="card-title"><?= gettext('Restore a Backup') ?></h3>
                    <p class="text-secondary"><?= gettext('Moving from another ChurchCRM server? Restore a backup made there. This replaces everything on this install.') ?></p>
                    <div class="mt-auto">
                        <a href="<?= SystemURLs::getRootPath() ?>/admin/system/restore" class="btn btn-outline-secondary"><?= gettext('Restore') ?></a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
$root = SystemURLs::getRootPath();
$guidance = [
    gettext('Shape your data') => [
        ['id' => 'guideProperties', 'title' => gettext('Properties'), 'done' => $hasProperties,
            'text' => gettext('Simple labels you attach to people, families and groups, then search and report on, such as "hosts a home group" or "needs transportation".'),
            'buttons' => [[gettext('Open properties'), '/people/properties/p']]],
        ['id' => 'guideCustomFields', 'title' => gettext('Custom Fields'),
            'text' => gettext('Your own extra data on people and families, as dates, numbers or dropdowns, for anything ChurchCRM does not track out of the box, such as a background check date.'),
            'buttons' => [[gettext('Person fields'), '/admin/people/custom-fields'], [gettext('Family Fields'), '/FamilyCustomFieldsEditor.php']]],
        ['id' => 'guideClassifications', 'title' => gettext('Classifications and family roles'),
            'text' => gettext('The lists imported and hand-entered people land in. Review the defaults before your data goes in, not after.'),
            'buttons' => [[gettext('Classifications'), '/admin/system/options?mode=classes'], [gettext('Family Roles'), '/admin/system/options?mode=famroles']]],
        ['id' => 'guideGroupTypes', 'title' => gettext('Group Types'),
            'text' => gettext('The structure your groups are created under. Review it alongside classifications.'),
            'buttons' => [[gettext('Group Types'), '/admin/system/options?mode=grptypes']]],
        ['id' => 'guideEventTypes', 'title' => gettext('Event Types'),
            'text' => gettext('The types attendance is recorded against. Set them up before the first Sunday, not during it.'),
            'buttons' => [[gettext('Event Types'), '/event/types']]],
    ],
    gettext('Get ready to run') => array_values(array_filter([
        $financeEnabled ? ['id' => 'guideFinance', 'title' => gettext('Finance basics'),
            'text' => gettext('Donation funds and the fiscal year. Skipping this shows up at year-end statements, the worst time to find out.'),
            'buttons' => [[gettext('Donation Funds'), '/finance/funds'], [gettext('Finance Settings'), '/admin/finance']]] : null,
        ['id' => 'guideTeam', 'title' => gettext('Your team'),
            'text' => gettext('Add staff and volunteer accounts with the right roles before go-live, instead of everyone sharing one admin login.'),
            'buttons' => [[gettext('Users'), '/admin/system/users']]],
        ['id' => 'guideAdminContact', 'title' => gettext('Your contact details'),
            'text' => gettext('Keep your own name and email current so system notices and password resets reach you.'),
            'buttons' => [[gettext('My details'), $adminContactUrl]]],
        ['id' => 'guidePlugins', 'title' => gettext('Plugins'),
            'text' => gettext('Turn on optional features such as extra integrations when you need them.'),
            'buttons' => [[gettext('Plugins'), '/plugins/management']]],
        ['id' => 'guideLocalization', 'title' => gettext('Localization and formats'),
            'text' => gettext('Language, date, time and currency formats that match how your church writes them.'),
            'buttons' => [[gettext('Localization & Formats'), '/admin/system/localization']]],
        ['id' => 'guideBackup', 'title' => gettext('Make a backup'),
            'text' => gettext('Make a first backup, download it, and keep a copy off this server.'),
            'buttons' => [[gettext('Back up'), '/admin/system/backup']]],
    ])),
];
?>
<div class="container-fluid" id="setupGuidance">
    <?php foreach ($guidance as $heading => $cards): ?>
        <h4 class="text-secondary mt-4 mb-3"><?= InputUtils::escapeHTML($heading) ?></h4>
        <div class="row row-cards">
            <?php foreach ($cards as $card): ?>
                <div class="col-sm-6 col-lg-4">
                    <div class="card h-100" id="<?= InputUtils::escapeAttribute($card['id']) ?>">
                        <div class="card-body d-flex flex-column">
                            <h3 class="card-title">
                                <?= InputUtils::escapeHTML($card['title']) ?>
                                <?php if (!empty($card['done'])): ?>
                                    <i class="fa-solid fa-circle-check text-success ms-1" title="<?= InputUtils::escapeAttribute(gettext('Done')) ?>"></i>
                                <?php endif; ?>
                            </h3>
                            <p class="text-secondary"><?= InputUtils::escapeHTML($card['text']) ?></p>
                            <div class="btn-list mt-auto">
                                <?php foreach ($card['buttons'] as [$label, $path]): ?>
                                    <a href="<?= InputUtils::escapeAttribute($root . $path) ?>" class="btn btn-outline-primary"><?= InputUtils::escapeHTML($label) ?></a>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>
</div>

<script src="<?= SystemURLs::assetVersioned('/skin/js/importDemoData.js') ?>"></script>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/admin-setup.min.js') ?>"></script>

<?php include SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
