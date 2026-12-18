<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';
?>

<div class="row">
    <div class="col-md-8">
        <div class="card">
            <form method="post" action="">
                <?= CSRFUtils::getTokenInputField('transfer_ownership') ?>
                <div class="card-body">
                    <p data-cy="transfer-ownership-summary"><?= sprintf(gettext('Make %s the Owner of this install. You stay an administrator but are no longer the Owner. Only the new Owner can transfer ownership again.'), '<strong>' . InputUtils::escapeHTML($target->getFullName()) . '</strong>') ?></p>
                    <?php if (!empty($error)) : ?>
                        <div class="alert alert-danger" role="alert" data-cy="transfer-ownership-error"><?= InputUtils::escapeHTML($error) ?></div>
                    <?php endif; ?>
                    <div class="mb-3">
                        <label for="CurrentPassword"><?= gettext('Your Current Password') ?>:</label>
                        <input type="password" name="CurrentPassword" id="CurrentPassword" class="form-control" autocomplete="current-password" required>
                    </div>
                </div>
                <div class="card-footer">
                    <button type="submit" class="btn btn-danger" data-cy="transfer-ownership-submit"><?= gettext('Transfer Ownership') ?></button>
                    <a class="btn btn-link" href="<?= SystemURLs::getRootPath() ?>/admin/system/users/<?= (int) $target->getId() ?>"><?= gettext('Cancel') ?></a>
                </div>
            </form>
        </div>
    </div>
</div>
<?php
require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
