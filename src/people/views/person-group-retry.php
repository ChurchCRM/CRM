<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';
?>
<form method="post" action="<?= InputUtils::escapeAttribute($formAction) ?>" name="GroupAssignmentRetryForm" id="groupAssignmentRetryForm">
    <?= CSRFUtils::getTokenInputField() ?>

    <div class="alert alert-warning" role="alert">
        <?= gettext('The person was saved, but one or more group assignments failed. Select the groups below and retry.') ?>
    </div>

    <div class="card clearfix">
        <div class="card-header">
            <h3 class="card-title"><?= gettext('Retry Group Assignment') ?></h3>
        </div>
        <div class="card-body">
            <label for="groupIds"><?= gettext('Groups') ?>:</label>
            <select name="GroupIds[]" id="groupIds" class="form-select" multiple size="6">
                <?php foreach ($availableGroups as $group) {
                    $groupId = (int) $group->getId();
                    if (!in_array($groupId, $selectedGroupIds, true)) {
                        continue;
                    } ?>
                    <option value="<?= $groupId ?>" selected><?= InputUtils::escapeHTML($group->getName()) ?></option>
                <?php } ?>
            </select>
            <div class="form-text"><?= gettext('Select the groups you want to retry.') ?></div>
        </div>
    </div>

    <div class="d-flex gap-2 mt-4">
        <button type="submit" name="GroupAssignmentRetrySubmit" value="1" class="btn btn-success">
            <?= gettext('Retry group assignments') ?>
        </button>
        <a href="<?= InputUtils::escapeAttribute($cancelUrl) ?>" class="btn btn-secondary"><?= gettext('Cancel') ?></a>
    </div>
</form>

<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
