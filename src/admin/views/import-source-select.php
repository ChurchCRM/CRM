<?php

use ChurchCRM\Service\ImportSourceProfiles;
use ChurchCRM\Utils\InputUtils;
?>
<div class="mb-3">
    <label class="form-label" for="import-source"><?= gettext('Where Is Your Data Now?') ?></label>
    <select id="import-source" name="source" class="form-select" aria-describedby="import-source-help">
        <?php foreach (ImportSourceProfiles::options() as $id => $name): ?>
            <option value="<?= InputUtils::escapeAttribute($id) ?>" <?= $importSource === $id ? 'selected' : '' ?>><?= InputUtils::escapeHTML($name) ?></option>
        <?php endforeach; ?>
    </select>
    <div class="form-text" id="import-source-help"><?= gettext('For an Excel export, save a copy as a CSV file before uploading it.') ?></div>
</div>
