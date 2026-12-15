<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

?>
<?php foreach (['peopleCleanup' => $cleanupLinks, 'peopleReports' => $links] as $sectionId => $sectionLinks) : ?>
<?php if ($sectionLinks === []) :
    continue;
endif; ?>
<div class="card mb-3" id="<?= InputUtils::escapeAttribute($sectionId) ?>">
    <?php if ($sectionId === 'peopleCleanup') : ?>
    <div class="card-header">
        <h2 class="card-title"><?= gettext('People Cleanup') ?></h2>
    </div>
    <?php endif; ?>
    <div class="list-group list-group-flush">
        <?php foreach ($sectionLinks as $link) : ?>
        <?php $href = InputUtils::escapeAttribute($sRootPath . $link['href']); ?>
        <div class="list-group-item">
            <div class="row align-items-center">
                <div class="col">
                    <a <?php if (isset($link['id'])) : ?>id="<?= InputUtils::escapeAttribute($link['id']) ?>"<?php endif; ?>
                       href="<?= $href ?>" class="fw-bold text-body">
                        <?= InputUtils::escapeHTML($link['title']) ?>
                    </a>
                    <?php if (isset($link['description'])) : ?>
                    <div class="text-secondary"><?= InputUtils::escapeHTML($link['description']) ?></div>
                    <?php endif; ?>
                </div>
                <div class="col-auto">
                    <a href="<?= $href ?>" class="btn btn-sm btn-outline-primary">
                        <i class="fa-solid fa-play me-1"></i><?= gettext('Run') ?>
                    </a>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endforeach; ?>
<?php
require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
