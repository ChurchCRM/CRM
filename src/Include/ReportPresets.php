<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\InputUtils;

/**
 * Saved presets panel of a report options page.
 *
 * @var string $presetReport report type the presets belong to
 * @var string $presetForm   id of the options form they fill
 */
?>
<div class="card mb-3" id="reportPresets" data-report="<?= InputUtils::escapeAttribute($presetReport) ?>" data-form="<?= InputUtils::escapeAttribute($presetForm) ?>" data-csrf-token="<?= InputUtils::escapeAttribute(CSRFUtils::generateToken()) ?>">
    <div class="card-header"><h3 class="card-title"><?= gettext('Saved Presets') ?></h3></div>
    <div class="card-body">
        <div class="row g-3">
            <div class="col-lg-6">
                <label class="form-label" for="reportPresetSelect"><?= gettext('Preset') ?></label>
                <div class="d-flex flex-wrap gap-2">
                    <select class="form-select w-auto flex-grow-1" id="reportPresetSelect">
                        <option value=""><?= gettext('Select a preset') ?></option>
                    </select>
                    <button type="button" class="btn btn-outline-primary" id="reportPresetLoad" disabled><?= gettext('Load') ?></button>
                    <button type="button" class="btn btn-outline-danger" id="reportPresetDelete" disabled><?= gettext('Delete') ?></button>
                </div>
            </div>
            <div class="col-lg-6">
                <label class="form-label" for="reportPresetName"><?= gettext('Preset Name') ?></label>
                <div class="d-flex flex-wrap gap-2">
                    <input type="text" class="form-control w-auto flex-grow-1" id="reportPresetName" maxlength="100">
                    <button type="button" class="btn btn-outline-primary" id="reportPresetSave"><?= gettext('Save Preset') ?></button>
                </div>
                <div class="form-text"><?= gettext('Saves the options on this page. An existing name is replaced.') ?></div>
            </div>
        </div>
    </div>
</div>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/report-presets.min.js') ?>" nonce="<?= SystemURLs::getCSPNonce() ?>"></script>
