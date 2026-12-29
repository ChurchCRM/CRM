<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\ImportSourceProfiles;
use ChurchCRM\Utils\InputUtils;

// Export paths verified in ChurchCRM/marketing's import-competitor-export-matrix-2026-12-02.md.
$sourceGuides = [
    'planning-center' => [
        'people' => gettext('In People, open Actions, choose Import & Export CSV, then Start Export. Choose Generate and send CSV. Download the file from the email within 48 hours.'),
        'giving' => gettext('In Giving, open the By Donation report and export it as a spreadsheet file (CSV).'),
        'groups' => gettext('For the people in a group, open that group and export its member list as a CSV file.'),
        'groupHelp' => true,
    ],
    'breeze' => [
        'people' => gettext('Open Account Settings, then Manage Account, then Export. Choose People to download your people and family details as an Excel file.'),
        'giving' => gettext('On the same Export screen, choose Contributions. If a large download fails, export one year at a time.'),
        'groupHelp' => true,
    ],
    'churchtrac' => [
        'people' => gettext('On the People screen, open the Reports tab. Choose Export to CSV to save your people as a spreadsheet file.'),
        'giving' => gettext('In Giving Reports, open Category Detail by Date. Save the report as a spreadsheet file (CSV).'),
        'groupHelp' => true,
    ],
    'church-community-builder' => [
        'people' => gettext('Open Reports & Metrics, then System Reports, then People. Choose Export Individuals for people or family details. You can also export a people list from People Search as a spreadsheet file (CSV).'),
        'giving' => gettext('In Financial Reports, open Transaction Detail, pick the dates, and save as a spreadsheet file (CSV). For gifts in Pushpay Giving, choose Export Transactions there.'),
        'groupHelp' => true,
    ],
];
$helpUrl = 'https://discord.gg/tuWyFzj3Nj';
$rosterImportUrl = SystemURLs::getRootPath() . '/admin/import/rosters';
?>
<section class="border rounded p-3 mb-3" id="import-source-guide" aria-labelledby="import-source-guide-title">
    <h4 id="import-source-guide-title"><?= gettext('Get Your Files Ready') ?></h4>
    <?php foreach (array_keys($importSources) as $id): ?>
        <div data-source="<?= InputUtils::escapeAttribute($id) ?>" <?= $id === $importSource ? '' : 'hidden' ?>>
            <?php if (isset($sourceGuides[$id])): ?>
                <?php $guide = $sourceGuides[$id]; ?>
                <p><?= gettext('Save your files before you cancel your old account.') ?></p>
                <dl class="mb-3">
                    <dt><?= gettext('People & Families') ?></dt>
                    <dd><?= InputUtils::escapeHTML($guide['people']) ?></dd>
                    <dt><?= gettext('Giving History') ?></dt>
                    <dd><?= InputUtils::escapeHTML($guide['giving']) ?></dd>
                    <dt><?= gettext('Groups') ?></dt>
                    <dd class="mb-0">
                        <?php if (isset($guide['groups']) || isset($rosterExportSteps[$id])): ?>
                            <div><?= InputUtils::escapeHTML($guide['groups'] ?? $rosterExportSteps[$id]) ?></div>
                        <?php endif; ?>
                        <?php if ($guide['groupHelp'] ?? false): ?>
                            <div><?= gettext('Add people to groups from a CSV with one membership per row.') ?></div>
                            <a href="<?= InputUtils::escapeAttribute($rosterImportUrl) ?>"><?= gettext('Import Group Rosters') ?></a>
                        <?php endif; ?>
                    </dd>
                </dl>
                <p><?= gettext('Keep a separate copy of your photos. Ask donors to set up recurring gifts again in your new giving system.') ?></p>
            <?php elseif ($id === ImportSourceProfiles::GENERIC): ?>
                <p><?= gettext('If your information is already in a spreadsheet, use separate files for people and families, giving history, and group members. Keep the column names in the first row.') ?></p>
                <p><?= gettext('For a different church system, ask us for help getting your files.') ?>
                    <a href="<?= InputUtils::escapeAttribute($helpUrl) ?>" target="_blank" rel="noopener noreferrer"><?= gettext('Discord Chat') ?></a>
                </p>
            <?php else: ?>
                <p><a href="<?= InputUtils::escapeAttribute($helpUrl) ?>" target="_blank" rel="noopener noreferrer"><?= gettext('Ask us for help getting your files on Discord.') ?></a></p>
            <?php endif; ?>
            <p><?= gettext('History such as tags and attendance cannot be imported from this screen.') ?></p>
            <p class="mb-0"><?= gettext('If you have an Excel file, open it and use Save As to save a spreadsheet file in CSV format before uploading it.') ?></p>
        </div>
    <?php endforeach; ?>
</section>
