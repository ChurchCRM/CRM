<?php

use ChurchCRM\dto\SystemURLs;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

?>

<?php if ($memberSignInOn) : ?>
<div class="alert alert-warning" id="dupEmailsSignInWarning" role="alert">
    <i class="fa-solid fa-triangle-exclamation me-2"></i><?= gettext("A shared email address can't be used to sign in to the member portal") ?>
    <?php if ($canFixSignInEmail) : ?>
        <a href="<?= SystemURLs::getRootPath() ?>/people/sign-in-email" class="alert-link ms-1"><?= gettext('Fix shared emails') ?></a>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="card">
    <div class="table-responsive">
        <table id="dupEmails" class="table table-vcenter table-hover card-table" data-can-merge="<?= $canMerge ? '1' : '0' ?>">
            <tbody></tbody>
        </table>
    </div>
</div>

<script src="<?= SystemURLs::assetVersioned('/skin/v2/people-duplicate-emails.min.js') ?>"></script>
<?php
require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
