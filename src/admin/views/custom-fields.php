<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\CustomFieldUtils;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$defaultSecurity = (int) array_search('bAll', $securityOptions, true);
$securitySelect = static function (int $selected) use ($securityOptions): void {
    foreach ($securityOptions as $optionId => $optionName) {
        $label = CustomFieldUtils::securityOptionLabel($optionName);
        echo '<option value="' . (int) $optionId . '"' . ($optionId === $selected ? ' selected' : '') . '>' . InputUtils::escapeHTML($label) . '</option>';
    }
};
?>
<form method="post" action="<?= InputUtils::escapeAttribute($formAction) ?>" data-custom-field-type="<?= InputUtils::escapeAttribute($recordType) ?>">
    <?= CSRFUtils::getTokenInputField($recordType . '_custom_fields') ?>
    <div class="card mb-4">
        <div class="card-status-top bg-success"></div>
        <div class="card-header">
            <h5 class="mb-0">
                <i class="fa-solid fa-plus"></i>
                <?= gettext('Add New Field') ?>
            </h5>
        </div>
        <div class="card-body">
            <div class="row">
                <div class="col-md-3">
                    <label for="newFieldType" class="form-label"><?= gettext('Type') ?>:</label>
                    <select id="newFieldType" name="newFieldType" class="form-select">
                        <?php foreach ($fieldTypes as $typeId => $typeName) : ?>
                            <option value="<?= (int) $typeId ?>"><?= InputUtils::escapeHTML($typeName) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label for="newFieldName" class="form-label"><?= gettext('Name') ?>:</label>
                    <input type="text" id="newFieldName" class="form-control" name="newFieldName" maxlength="40">
                    <?php if ($addError !== null) : ?>
                        <small class="text-danger d-block mt-1"><?= InputUtils::escapeHTML($addError) ?></small>
                    <?php endif; ?>
                </div>
                <div class="col-md-3">
                    <label for="newFieldSec" class="form-label"><?= gettext('Security Option') ?></label>
                    <select id="newFieldSec" name="newFieldSec" class="form-select">
                        <?php $securitySelect($defaultSecurity); ?>
                    </select>
                </div>
                <div class="col-md-3 d-flex align-items-end">
                    <button type="submit" class="btn btn-success w-100" name="addField">
                        <i class="fa-solid fa-plus"></i>
                        <?= gettext('Add New Field') ?>
                    </button>
                </div>
            </div>
        </div>
    </div>

    <?php if ($fields === []) : ?>
        <div class="alert alert-info" role="alert">
            <i class="fa-solid fa-circle-info"></i>
            <?= InputUtils::escapeHTML($emptyText) ?>
        </div>
    <?php else : ?>
        <div class="alert alert-info" role="alert">
            <i class="fa-solid fa-circle-info me-1"></i>
            <?= gettext('Name changes require saving. Reorder and delete actions in the action menu take effect immediately.') ?>
        </div>
        <?php if ($errors !== []) : ?>
            <div class="alert alert-danger" role="alert">
                <i class="fa-solid fa-circle-exclamation"></i>
                <strong><?= gettext('Invalid fields or selections.') ?></strong>
                <?= gettext('Changes not saved! Please correct and try again!') ?>
            </div>
        <?php endif; ?>
        <div class="card">
            <div class="card-header d-flex align-items-center">
                <h5 class="mb-0">
                    <i class="fa-solid fa-list me-2"></i>
                    <?= InputUtils::escapeHTML($existingTitle) ?>
                </h5>
                <span class="badge bg-info text-white ms-auto"><?= count($fields) ?> <?= gettext('fields') ?></span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover table-sm card-table mb-0 custom-fields-table">
                        <thead>
                            <tr>
                                <th><?= gettext('Type') ?></th>
                                <th><?= gettext('Name') ?></th>
                                <th><?= gettext('Special option') ?></th>
                                <th><?= gettext('Security Option') ?></th>
                                <th class="text-center no-export w-1"><?= gettext('Actions') ?></th>
                            </tr>
                        </thead>
                        <tbody>

                <?php foreach ($fields as $index => $field) :
                    $id = $field['id'];
                    $inputName = 'fields[' . $id . ']';
                    $isFirst = $index === 0;
                    $isLast = $index === count($fields) - 1;
                    ?>
                    <tr>
                        <td>
                            <span class="badge bg-light text-dark"><?= InputUtils::escapeHTML($fieldTypes[$field['typeId']] ?? '') ?></span>
                        </td>
                        <td>
                            <input type="text" name="<?= InputUtils::escapeAttribute($inputName . '[name]') ?>" value="<?= InputUtils::escapeAttribute($field['name']) ?>" class="form-control form-control-sm" maxlength="40">
                            <?php if (isset($errors[$id]['name'])) : ?>
                                <small class="text-danger d-block mt-1"><?= InputUtils::escapeHTML($errors[$id]['name']) ?></small>
                            <?php endif; ?>
                            <?php if ($field['invalidColumn'] ?? false) : ?>
                                <small class="text-danger d-block mt-1"><?= gettext('This field is damaged: its stored format is not recognized, so it is not shown in the editors. Its saved values are unchanged.') ?></small>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($field['typeId'] === 9) : ?>
                                <select name="<?= InputUtils::escapeAttribute($inputName . '[special]') ?>" class="form-select form-select-sm">
                                    <option value="0"><?= gettext('Select a group') ?></option>
                                    <?php foreach ($groups as $groupId => $groupName) : ?>
                                        <option value="<?= (int) $groupId ?>" <?= $field['special'] === $groupId ? 'selected' : '' ?>><?= InputUtils::escapeHTML($groupName) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <?php if (isset($errors[$id]['special'])) : ?>
                                    <small class="text-danger d-block mt-1"><?= InputUtils::escapeHTML($errors[$id]['special']) ?></small>
                                <?php elseif (!isset($groups[$field['special']])) : ?>
                                    <small class="text-warning d-block mt-1 js-needs-group"><?= gettext('This field has no group. Select one to use it.') ?></small>
                                <?php endif; ?>
                            <?php elseif ($field['typeId'] === 12) : ?>
                                <a href="<?= InputUtils::escapeAttribute($sRootPath . '/admin/system/options?mode=' . $listMode . '&ListID=' . $field['special']) ?>" target="_blank"><?= gettext('Edit List Options') ?></a>
                            <?php endif; ?>
                        </td>
                        <td>
                            <select name="<?= InputUtils::escapeAttribute($inputName . '[fieldSecurity]') ?>" class="form-select form-select-sm">
                                <?php $securitySelect(isset($securityOptions[$field['fieldSecurity']]) ? $field['fieldSecurity'] : $defaultSecurity); ?>
                            </select>
                        </td>
                        <td class="w-1">
                            <div class="dropdown">
                                <button class="btn btn-sm btn-ghost-secondary" type="button" data-bs-toggle="dropdown" data-bs-display="static" aria-expanded="false">
                                    <i class="fa-solid fa-ellipsis-vertical"></i>
                                </button>
                                <div class="dropdown-menu dropdown-menu-end">
                                    <?php if (!$isFirst) : ?>
                                        <button type="button" class="dropdown-item js-reorder-field" data-field-id="<?= InputUtils::escapeAttribute($id) ?>" data-direction="up"><i class="fa-solid fa-arrow-up me-2"></i><?= gettext('Move up') ?></button>
                                    <?php endif; ?>
                                    <?php if (!$isLast) : ?>
                                        <button type="button" class="dropdown-item js-reorder-field" data-field-id="<?= InputUtils::escapeAttribute($id) ?>" data-direction="down"><i class="fa-solid fa-arrow-down me-2"></i><?= gettext('Move down') ?></button>
                                    <?php endif; ?>
                                    <?php if (!$isFirst || !$isLast) : ?>
                                        <div class="dropdown-divider"></div>
                                    <?php endif; ?>
                                    <?php if ($field['invalidColumn'] ?? false) : ?>
                                        <button type="button" class="dropdown-item js-repair-field"
                                            data-field-name="<?= InputUtils::escapeAttribute($field['name']) ?>"
                                            data-field-id="<?= InputUtils::escapeAttribute($id) ?>">
                                            <i class="fa-solid fa-wrench me-2"></i><?= gettext('Repair') ?>
                                        </button>
                                        <div class="dropdown-divider"></div>
                                    <?php endif; ?>
                                    <button type="button" class="dropdown-item text-danger js-delete-field"
                                        data-field-name="<?= InputUtils::escapeAttribute($field['name']) ?>"
                                        data-field-id="<?= InputUtils::escapeAttribute($id) ?>">
                                        <i class="fa-solid fa-trash me-2"></i><?= gettext('Delete') ?>
                                    </button>
                                </div>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>

                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <div class="d-flex justify-content-center my-3">
            <button type="submit" class="btn btn-primary" name="saveChanges">
                <i class="fa-solid fa-floppy-disk"></i>
                <?= gettext('Save Changes') ?>
            </button>
        </div>
    <?php endif; ?>
</form>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/people-custom-fields-editor.min.js') ?>"></script>
<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
