<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\PersonQuery;

// A church with only a handful of people still has its data to bring in.
if (!AuthenticationManager::getCurrentUser()->isAdmin() || PersonQuery::create()->count() >= 10) {
    return;
}
?>
<div class="card mb-3" id="setupDataBanner">
    <div class="card-status-start bg-primary"></div>
    <div class="card-body d-flex flex-wrap align-items-center gap-3">
        <span class="bg-primary text-white avatar rounded-circle"><i class="fa-solid fa-database icon"></i></span>
        <div class="flex-fill">
            <h3 class="card-title mb-1"><?= gettext('Set Up Your Data') ?></h3>
            <div class="text-body-secondary"><?= gettext('Add your church data, restore a backup, or explore with demo data') ?></div>
        </div>
        <a href="<?= SystemURLs::getRootPath() ?>/admin/setup" class="btn btn-primary"><?= gettext('Set Up Your Data') ?></a>
    </div>
</div>
