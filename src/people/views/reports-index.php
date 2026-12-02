<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

?>
<div class="card">
    <div class="list-group list-group-flush" id="peopleReports">
        <?php foreach ($links as $link) : ?>
        <?php $href = InputUtils::escapeAttribute($sRootPath . $link['href']); ?>
        <div class="list-group-item">
            <div class="row align-items-center">
                <div class="col">
                    <a <?php if (isset($link['id'])) : ?>id="<?= InputUtils::escapeAttribute($link['id']) ?>"<?php endif; ?>
                       href="<?= $href ?>" class="fw-bold text-body">
                        <?= InputUtils::escapeHTML($link['title']) ?>
                    </a>
                    <div class="text-secondary"><?= InputUtils::escapeHTML($link['description']) ?></div>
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
<?php
require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
