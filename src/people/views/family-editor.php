<?php

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Family;
use ChurchCRM\Service\GradeService;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\CustomFieldUtils;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$fieldError = static function (?string $message): void {
    if (($message ?? '') !== '') {
        echo '<span class="text-danger small">' . InputUtils::escapeHTML($message) . '</span>';
    }
};
$zipClass = SystemConfig::getBooleanValue('bForceUppercaseZip') ? ' text-uppercase' : '';
$monthNames = [gettext('January'), gettext('February'), gettext('March'), gettext('April'), gettext('May'), gettext('June'), gettext('July'), gettext('August'), gettext('September'), gettext('October'), gettext('November'), gettext('December')];
?>
<form method="post" action="<?= InputUtils::escapeAttribute($formAction) ?>" id="familyEditor">
    <?= CSRFUtils::getTokenInputField() ?>
    <input type="hidden" name="FamCount" value="<?= count($members) ?>">
    <input type="hidden" id="stateType" name="stateType" value="">
    <input type="hidden" id="secondStateType" name="secondStateType" value="">

    <?php if ($hasErrors) { ?>
    <div class="alert alert-danger alert-dismissable" role="alert">
        <i class="fa-solid fa-ban me-2"></i>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        <?= gettext('Invalid fields or selections. Changes not saved! Please correct and try again!') ?>
    </div>
    <?php } ?>

    <div class="card clearfix">
        <div class="card-header d-flex align-items-center">
            <h3 class="card-title"><?= gettext('Family Info') ?></h3>
        </div>
        <div class="card-body">
            <div class="row">
                <div class="mb-3 col-12 col-md-6">
                    <label for="FamilyName"><?= gettext('Family Name') ?>:</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fa-solid fa-people-roof"></i></span>
                        <input type="text" name="Name" id="FamilyName" value="<?= InputUtils::escapeAttribute($form['name']) ?>" maxlength="48" class="form-control">
                    </div>
                    <?php $fieldError($errors['name'] ?? null); ?>
                </div>
                <?php if (!SystemConfig::getBooleanValue('bHideWeddingDate')) { ?>
                <div class="mb-3 col-12 col-sm-6 col-md-4">
                    <label for="WeddingDate"><?= gettext('Wedding Date') ?>:</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fa-solid fa-heart"></i></span>
                        <input type="text" class="form-control date-picker" name="WeddingDate" id="WeddingDate" value="<?= InputUtils::escapeAttribute(DateTimeUtils::formatForDatePicker($form['weddingDate'])) ?>" maxlength="12" placeholder="<?= InputUtils::escapeAttribute(DateTimeUtils::datePickerJsFormat()) ?>">
                    </div>
                    <?php $fieldError($errors['weddingDate'] ?? null); ?>
                </div>
                <?php } ?>
            </div>
        </div>
    </div>

    <div class="card clearfix">
        <div class="card-header d-flex align-items-center">
            <h3 class="card-title"><?= gettext('Location & Contact Information') ?></h3>
        </div>
        <div class="card-body">
            <div class="row">
                <div class="col-12">
                    <h5 class="text-body-secondary mb-3"><?= gettext('Address') ?></h5>
                </div>
            </div>
            <div class="row">
                <div class="mb-3 col-12 col-md-6">
                    <label for="Address1"><?= gettext('Address') ?> 1:</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fa-solid fa-location-dot"></i></span>
                        <input type="text" id="Address1" name="Address1" value="<?= InputUtils::escapeAttribute($form['address1']) ?>" maxlength="250" class="form-control">
                    </div>
                </div>
                <div class="mb-3 col-12 col-md-6">
                    <label for="Address2"><?= gettext('Address') ?> 2:</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fa-solid fa-location-dot"></i></span>
                        <input type="text" id="Address2" name="Address2" value="<?= InputUtils::escapeAttribute($form['address2']) ?>" maxlength="250" class="form-control">
                    </div>
                </div>
            </div>
            <div class="row">
                <div class="mb-3 col-12 col-sm-6 col-md-4">
                    <label for="City"><?= gettext('City') ?>:</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fa-solid fa-city"></i></span>
                        <input type="text" id="City" name="City" value="<?= InputUtils::escapeAttribute($form['city']) ?>" maxlength="50" class="form-control">
                    </div>
                </div>
                <div id="stateOptionDiv" class="mb-3 col-12 col-sm-6 col-md-3">
                    <label for="State"><?= gettext('State') ?>:</label>
                    <select id="State" name="State" class="form-select" data-user-selected="<?= InputUtils::escapeAttribute($form['state']) ?>" data-system-default="<?= SystemConfig::getValueForAttr('sDefaultState') ?>">
                    </select>
                </div>
                <div id="stateInputDiv" class="mb-3 col-12 col-sm-6 col-md-3 d-none">
                    <label for="StateTextbox"><?= gettext('State') ?>:</label>
                    <input id="StateTextbox" type="text" class="form-control" name="StateTextbox" value="<?= InputUtils::escapeAttribute($form['state']) ?>" maxlength="30">
                </div>
                <div class="mb-3 col-12 col-sm-6 col-md-2">
                    <label for="Zip"><?= gettext('ZIP Code') ?>:</label>
                    <input type="text" id="Zip" name="Zip" class="form-control<?= $zipClass ?>" value="<?= InputUtils::escapeAttribute($form['zip']) ?>" maxlength="10">
                </div>
                <div class="mb-3 col-12 col-sm-6 col-md-3">
                    <label for="Country"><?= gettext('Country') ?>:</label>
                    <select id="Country" name="Country" class="form-select" data-user-selected="<?= InputUtils::escapeAttribute($form['country']) ?>" data-system-default="<?= SystemConfig::getValueForAttr('sDefaultCountry') ?>">
                    </select>
                </div>
            </div>
            <?php if (!SystemConfig::getBooleanValue('bHideLatLon')) { ?>
                <div class="row">
                    <?php foreach ([['Latitude', gettext('Latitude'), $form['latitude']], ['Longitude', gettext('Longitude'), $form['longitude']]] as [$coordinateField, $coordinateLabel, $coordinate]) { ?>
                        <div class="mb-3 col-12 col-sm-6 col-md-3">
                            <label for="<?= $coordinateField ?>"><?= $coordinateLabel ?>:</label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fa-solid fa-globe"></i></span>
                                <input type="text" class="form-control" id="<?= $coordinateField ?>" name="<?= $coordinateField ?>" value="<?= $coordinate ? InputUtils::escapeAttribute((string) $coordinate) : '' ?>" maxlength="50">
                            </div>
                        </div>
                    <?php } ?>
                </div>
            <?php } ?>

            <?php
            $secondAddressExpanded = $form['secondIsMailing']
                || trim($form['secondAddress1']) !== ''
                || trim($form['secondAddress2']) !== ''
                || trim($form['secondCity']) !== ''
                || trim($form['secondZip']) !== ''
                || isset($errors['secondAddress']);
            ?>
            <div class="row mt-4">
                <div class="col-12">
                    <button class="btn btn-link p-0 text-decoration-none text-body-secondary fw-bold" type="button"
                            id="secondAddressToggle" data-bs-toggle="collapse" data-bs-target="#secondAddressSection"
                            aria-expanded="<?= $secondAddressExpanded ? 'true' : 'false' ?>" aria-controls="secondAddressSection">
                        <i class="fa-solid fa-chevron-down me-1"></i><?= gettext('Second Address') ?>
                        <span class="text-body-secondary fw-normal ms-1">(<?= gettext('optional') ?>)</span>
                    </button>
                    <?php if (isset($errors['secondAddress'])) { ?>
                    <div class="small mt-1" id="SecondAddressError"><span class="text-danger"><?= InputUtils::escapeHTML($errors['secondAddress']) ?></span></div>
                    <?php } ?>
                </div>
            </div>
            <div class="collapse<?= $secondAddressExpanded ? ' show' : '' ?>" id="secondAddressSection">
                <div class="row mt-3">
                    <div class="mb-3 col-12 col-md-6">
                        <label for="SecondAddress1"><?= gettext('Address') ?> 1:</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fa-solid fa-location-dot"></i></span>
                            <input type="text" id="SecondAddress1" name="SecondAddress1" value="<?= InputUtils::escapeAttribute($form['secondAddress1']) ?>" maxlength="250" class="form-control">
                        </div>
                    </div>
                    <div class="mb-3 col-12 col-md-6">
                        <label for="SecondAddress2"><?= gettext('Address') ?> 2:</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fa-solid fa-location-dot"></i></span>
                            <input type="text" id="SecondAddress2" name="SecondAddress2" value="<?= InputUtils::escapeAttribute($form['secondAddress2']) ?>" maxlength="250" class="form-control">
                        </div>
                    </div>
                </div>
                <div class="row">
                    <div class="mb-3 col-12 col-sm-6 col-md-4">
                        <label for="SecondCity"><?= gettext('City') ?>:</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fa-solid fa-city"></i></span>
                            <input type="text" id="SecondCity" name="SecondCity" value="<?= InputUtils::escapeAttribute($form['secondCity']) ?>" maxlength="50" class="form-control">
                        </div>
                    </div>
                    <div id="secondStateOptionDiv" class="mb-3 col-12 col-sm-6 col-md-3">
                        <label for="SecondState"><?= gettext('State') ?>:</label>
                        <select id="SecondState" name="SecondState" class="form-select" data-user-selected="<?= InputUtils::escapeAttribute($form['secondState']) ?>" data-system-default="">
                        </select>
                    </div>
                    <div id="secondStateInputDiv" class="mb-3 col-12 col-sm-6 col-md-3 d-none">
                        <label for="SecondStateTextbox"><?= gettext('State') ?>:</label>
                        <input id="SecondStateTextbox" type="text" class="form-control" name="SecondStateTextbox" value="<?= InputUtils::escapeAttribute($form['secondState']) ?>" maxlength="30">
                    </div>
                    <div class="mb-3 col-12 col-sm-6 col-md-2">
                        <label for="SecondZip"><?= gettext('ZIP Code') ?>:</label>
                        <input type="text" id="SecondZip" name="SecondZip" class="form-control<?= $zipClass ?>" value="<?= InputUtils::escapeAttribute($form['secondZip']) ?>" maxlength="10">
                    </div>
                    <div class="mb-3 col-12 col-sm-6 col-md-3">
                        <label for="SecondCountry"><?= gettext('Country') ?>:</label>
                        <select id="SecondCountry" name="SecondCountry" class="form-select" data-user-selected="<?= InputUtils::escapeAttribute($form['secondCountry']) ?>" data-system-default="<?= SystemConfig::getValueForAttr('sDefaultCountry') ?>">
                        </select>
                    </div>
                </div>
                <div class="row">
                    <div class="mb-3 col-12">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="SecondIsMailing" name="SecondIsMailing" value="1" <?= $form['secondIsMailing'] ? 'checked' : '' ?>>
                            <label class="form-check-label" for="SecondIsMailing"><?= gettext('This is the mailing address') ?></label>
                        </div>
                        <div class="form-text"><?= gettext('Mail goes to the second address; the primary address stays the physical location used for maps and directions.') ?></div>
                    </div>
                </div>
            </div>

            <div class="row mt-4">
                <div class="col-12">
                    <h5 class="text-body-secondary mb-3"><?= gettext('Contact') ?></h5>
                </div>
            </div>
            <div class="row">
                <div class="mb-3 col-12 col-md-6">
                    <label for="HomePhone"><?= gettext('Home Phone') ?>:</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fa-solid fa-house"></i></span>
                        <input type="text" id="HomePhone" name="HomePhone" value="<?= InputUtils::escapeAttribute($form['homePhone']) ?>" maxlength="30" class="form-control" data-phone-mask='{"mask":"<?= SystemConfig::getValueForAttr('sPhoneFormat') ?>"}'>
                        <span class="input-group-text gap-2">
                            <input class="form-check-input mt-0" type="checkbox" id="NoFormat_HomePhone" name="NoFormat_HomePhone" value="1" <?= $form['noFormatHomePhone'] ? 'checked' : '' ?>>
                            <label class="form-check-label" for="NoFormat_HomePhone"><?= gettext('No format') ?></label>
                        </span>
                    </div>
                </div>
            </div>
            <?php if (!SystemConfig::getBooleanValue('bHideFamilyNewsletter')) { ?>
            <div class="row">
                <div class="mb-3 col-12 col-md-6">
                    <div class="form-check">
                        <input type="checkbox" class="form-check-input" id="SendNewsLetter" name="SendNewsLetter" value="1" <?= $form['sendNewsletter'] ? 'checked' : '' ?>>
                        <label class="form-check-label" for="SendNewsLetter"><?= gettext('Send Newsletter') ?></label>
                    </div>
                </div>
            </div>
            <?php } ?>
        </div>
    </div>
    <?php if (SystemConfig::getBooleanValue('bUseDonationEnvelopes')) { ?>
        <div class="card clearfix">
            <div class="card-header d-flex align-items-center">
                <h3 class="card-title"><?= gettext('Envelope Info') ?></h3>
            </div>
            <div class="card-body">
                <div class="row">
                    <div class="mb-3 col-12 col-sm-6 col-md-4">
                        <label for="Envelope"><?= gettext('Envelope Number') ?>:</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fa-solid fa-envelope-open-text"></i></span>
                            <input type="text" id="Envelope" name="Envelope" class="form-control" value="<?= InputUtils::escapeAttribute((string) $form['envelope']) ?>" maxlength="50">
                        </div>
                    </div>
                </div>
            </div>
        </div>
    <?php } ?>
    <?php if ($hasCustomFields) { ?>
        <div class="card clearfix">
            <div class="card-header d-flex align-items-center">
                <h3 class="card-title"><?= gettext('Custom Fields') ?></h3>
            </div>
            <div class="card-body">
                <?php foreach ($customFields as $customField) {
                    $fieldId = $customField->getField(); ?>
                    <div class="row">
                        <div class="mb-3 col-12 col-md-6">
                            <label for="<?= InputUtils::escapeAttribute($fieldId) ?>"><?= InputUtils::escapeHTML($customField->getName()) ?></label>
                            <?php CustomFieldUtils::renderForm($customField->getTypeId(), $fieldId, trim((string) ($customValues[$fieldId] ?? '')), $customField->getCustomSpecial(), $firstPass); ?>
                            <?php $fieldError($customErrors[$fieldId] ?? null); ?>
                        </div>
                    </div>
                <?php } ?>
            </div>
        </div>
    <?php } ?>
    <div class="card clearfix">
        <div class="card-header d-flex align-items-center">
            <h3 class="card-title"><?= gettext('Family Members') ?></h3>
        </div>
        <div class="card-body">
            <?php if ($members !== []) { ?>
                <?php if ($isNew) { ?>
                <div class="alert alert-info mb-3">
                    <i class="fa-solid fa-circle-info"></i> <?= gettext('You may create family members now or add them later. All entries will become new person records.') ?>
                </div>
                <?php } ?>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead>
                            <tr class="text-center">
                                <th><?= gettext('First') ?></th>
                                <th><?= gettext('Middle') ?></th>
                                <th><?= gettext('Last') ?></th>
                                <th><?= gettext('Suffix') ?></th>
                                <th><?= gettext('Gender') ?></th>
                                <th><?= gettext('Role') ?></th>
                                <th><?= gettext('Birth Month') ?></th>
                                <th><?= gettext('Birth Day') ?></th>
                                <th><?= gettext('Birth Year') ?></th>
                                <th><?= gettext('Classification') ?></th>
                                <th><?= gettext('Grade') ?></th>
                            </tr>
                        </thead>
                        <tbody id="familyMembersTbody">
                        <?php foreach ($members as $row => $member) {
                            $memberErrors = $errors['members'][$row] ?? []; ?>
                            <tr>
                                <td>
                                    <input type="hidden" name="PersonID<?= $row ?>" value="<?= (int) $member['personId'] ?>">
                                    <input name="FirstName<?= $row ?>" type="text" value="<?= InputUtils::escapeAttribute($member['firstName']) ?>" class="form-control form-control-sm">
                                    <?php $fieldError($memberErrors['firstName'] ?? null); ?>
                                    <?php if ($member['deceased']) { ?><span class="badge bg-secondary-lt text-secondary mt-1"><?= gettext('Deceased') ?></span><?php } ?>
                                </td>
                                <td>
                                    <input name="MiddleName<?= $row ?>" type="text" value="<?= InputUtils::escapeAttribute($member['middleName']) ?>" class="form-control form-control-sm">
                                </td>
                                <td>
                                    <input name="LastName<?= $row ?>" type="text" value="<?= InputUtils::escapeAttribute($member['lastName']) ?>" class="form-control form-control-sm">
                                </td>
                                <td>
                                    <input name="Suffix<?= $row ?>" type="text" value="<?= InputUtils::escapeAttribute($member['suffix']) ?>" class="form-control form-control-sm" maxlength="50">
                                </td>
                                <td>
                                    <select name="Gender<?= $row ?>" class="form-select form-select-sm">
                                        <option value="0" <?= $member['gender'] === 0 ? 'selected' : '' ?>>-</option>
                                        <option value="1" <?= $member['gender'] === 1 ? 'selected' : '' ?>><?= gettext('Male') ?></option>
                                        <option value="2" <?= $member['gender'] === 2 ? 'selected' : '' ?>><?= gettext('Female') ?></option>
                                    </select>
                                </td>
                                <td>
                                    <select name="Role<?= $row ?>" class="form-select form-select-sm">
                                        <option value="0" <?= (int) $member['roleId'] === 0 ? 'selected' : '' ?>>-</option>
                                        <?php foreach ($familyRoles as $role) { ?>
                                            <option value="<?= (int) $role->getOptionId() ?>" <?= (int) $member['roleId'] === (int) $role->getOptionId() ? 'selected' : '' ?>><?= InputUtils::escapeHTML($role->getOptionName()) ?></option>
                                        <?php } ?>
                                    </select>
                                </td>
                                <td>
                                    <select name="BirthMonth<?= $row ?>" class="form-select form-select-sm">
                                        <option value="0" <?= (int) $member['birthMonth'] === 0 ? 'selected' : '' ?>>-</option>
                                        <?php foreach ($monthNames as $index => $monthName) { ?>
                                            <option value="<?= sprintf('%02d', $index + 1) ?>" <?= (int) $member['birthMonth'] === $index + 1 ? 'selected' : '' ?>><?= $monthName ?></option>
                                        <?php } ?>
                                    </select>
                                </td>
                                <td>
                                    <select name="BirthDay<?= $row ?>" class="form-select form-select-sm">
                                        <option value="0">-</option>
                                        <?php for ($day = 1; $day < 32; $day++) { ?>
                                            <option value="<?= sprintf('%02d', $day) ?>" <?= (int) $member['birthDay'] === $day ? 'selected' : '' ?>><?= $day ?></option>
                                        <?php } ?>
                                    </select>
                                </td>
                                <td>
                                    <input name="BirthYear<?= $row ?>" type="text" value="<?= $member['birthYear'] === null ? '' : (int) $member['birthYear'] ?>" class="form-control form-control-sm" maxlength="4">
                                    <?php $fieldError($memberErrors['birthDate'] ?? null); ?>
                                </td>
                                <td>
                                    <select name="Classification<?= $row ?>" class="form-select form-select-sm">
                                        <option value="0" <?= (int) $member['classificationId'] === 0 ? 'selected' : '' ?>>-</option>
                                        <option value="" disabled>-----------------------</option>
                                        <?php foreach ($classifications as $classification) { ?>
                                            <option value="<?= (int) $classification->getOptionId() ?>" <?= (int) $member['classificationId'] === (int) $classification->getOptionId() ? 'selected' : '' ?>><?= InputUtils::escapeHTML($classification->getOptionName()) ?></option>
                                        <?php } ?>
                                    </select>
                                </td>
                                <td>
                                    <select name="Grade<?= $row ?>" class="form-select form-select-sm">
                                        <option value="">-</option>
                                        <?php foreach (GradeService::names() as $gradeId => $gradeName) { ?>
                                            <option value="<?= (int) $gradeId ?>"<?= $member['gradeId'] === $gradeId ? ' selected' : '' ?>><?= InputUtils::escapeHTML($gradeName) ?></option>
                                        <?php } ?>
                                    </select>
                                </td>
                            </tr>
                        <?php } ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($isNew) { ?>
                <div class="mt-3">
                    <button type="button" class="btn btn-outline-primary btn-sm" id="addFamilyMemberRow">
                        <i class="fa-solid fa-plus"></i><?= gettext('Add Another Family Member') ?>
                    </button>
                </div>
                <?php } ?>
            <?php } ?>
        </div>
    </div>

    <div class="card clearfix mt-3" id="external-id-card">
        <div class="card-body">
            <div class="row">
                <div class="col-12 col-sm-6 col-md-4">
                    <label for="ExternalID"><?= gettext('External Family ID') ?>:</label>
                    <input type="text" name="ExternalID" id="ExternalID" class="form-control"
                        value="<?= InputUtils::escapeAttribute($form['externalId']) ?>" maxlength="<?= Family::EXTERNAL_ID_MAX_LENGTH ?>">
                    <?php if (isset($errors['externalId'])) { ?>
                        <span class="text-danger small" id="ExternalIDError"><?= InputUtils::escapeHTML($errors['externalId']) ?></span>
                    <?php } ?>
                </div>
            </div>
        </div>
    </div>

    <div class="d-flex gap-2 mt-4">
        <button type="submit" name="FamilySubmit" class="btn btn-success flex-grow-1">
            <i class="fa-solid fa-check me-2"></i><?= gettext('Save') ?>
        </button>
        <?php if ($canAddRecords) { ?>
        <button type="submit" name="FamilySubmitAndAdd" class="btn btn-info flex-grow-1">
            <i class="fa-solid fa-people-roof me-2"></i><?= gettext('Save and Add New Family') ?>
        </button>
        <?php } ?>
        <a href="<?= InputUtils::escapeAttribute($cancelUrl) ?>" class="btn btn-secondary">
            <i class="fa-solid fa-xmark me-2"></i><?= gettext('Cancel') ?>
        </a>
    </div>
</form>

<script nonce="<?= SystemURLs::getCSPNonce() ?>">window.CRM.familyEditor = <?= InputUtils::jsonEncodeForScript($scriptConfig) ?>;</script>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/dropdown-manager.min.js') ?>"></script>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/people-family-editor.min.js') ?>"></script>

<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
