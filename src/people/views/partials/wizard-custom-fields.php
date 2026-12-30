<?php
/**
 * Custom field inputs for the Add Family and Add Person wizards. Date fields send ISO dates.
 *
 * Variables: $customFields list<PersonCustomMaster|FamilyCustomMaster> fields the user may see
 */

use ChurchCRM\model\ChurchCRM\PersonCustomMaster;
use ChurchCRM\Utils\CustomFieldUtils;
use ChurchCRM\Utils\InputUtils;

?>
<div class="row">
    <?php foreach ($customFields as $customField): ?>
    <?php
    $isPersonField = $customField instanceof PersonCustomMaster;
    $fieldId = $isPersonField ? $customField->getId() : $customField->getField();
    $special = $isPersonField ? $customField->getSpecial() : $customField->getCustomSpecial();
    ?>
    <div class="col-12 col-md-6 mb-3" data-custom-field="<?= InputUtils::escapeAttribute($fieldId) ?>" data-custom-label="<?= InputUtils::escapeAttribute($customField->getName()) ?>" data-custom-type="<?= (int) $customField->getTypeId() ?>">
        <label class="form-label" for="<?= InputUtils::escapeAttribute($fieldId) ?>"><?= InputUtils::escapeHTML($customField->getName()) ?></label>
        <?php if ((int) $customField->getTypeId() === 2): ?>
        <input type="date" class="form-control" id="<?= InputUtils::escapeAttribute($fieldId) ?>" name="<?= InputUtils::escapeAttribute($fieldId) ?>">
        <?php else: ?>
        <?php CustomFieldUtils::renderForm($customField->getTypeId(), $fieldId, '', $special, true); ?>
        <?php endif; ?>
        <?php if ((int) $customField->getTypeId() === 10): ?>
        <div class="invalid-feedback d-none" id="<?= InputUtils::escapeAttribute($fieldId) ?>-error">
            <?= InputUtils::escapeHTML(sprintf(gettext('Enter an amount up to %1$s with up to two decimal places, using %2$s as the decimal separator.'), '99999999.99', '.')) ?>
        </div>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>
</div>
