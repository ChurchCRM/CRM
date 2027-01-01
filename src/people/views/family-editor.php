<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\GradeService;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\CustomFieldUtils;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\MessengerLinks;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$fieldError = static function (?string $message): void {
    if (($message ?? '') !== '') {
        echo '<span class="text-danger small">' . InputUtils::escapeHTML($message) . '</span>';
    }
};
$zipClass = SystemConfig::getBooleanValue('bForceUppercaseZip') ? ' text-uppercase' : '';
$monthNames = [gettext('January'), gettext('February'), gettext('March'), gettext('April'), gettext('May'), gettext('June'), gettext('July'), gettext('August'), gettext('September'), gettext('October'), gettext('November'), gettext('December')];
// The row is a number for a saved member and "__row__" for the "add member" template.
$memberBlock = static function (int|string $row, array $member, array $memberErrors) use ($fieldError, $monthNames, $familyRoles, $classifications): void {
    $memberName = trim($member['firstName'] . ' ' . $member['lastName']); ?>
    <div class="family-member border rounded mb-3">
        <input type="hidden" name="PersonID<?= $row ?>" value="<?= $member['personId'] > 0 ? (int) $member['personId'] : '' ?>">
        <div class="px-3 py-1 border-bottom rounded-top bg-body-tertiary">
            <span class="fw-bold"><?= gettext('Family Member') ?> <?= $row ?></span>
            <?php if ($memberName !== '') { ?>
            <span class="text-body-secondary ms-2"><?= InputUtils::escapeHTML($memberName) ?></span>
            <?php } ?>
            <?php if ($member['deceased']) { ?><span class="badge bg-secondary-lt text-secondary ms-2"><?= gettext('Deceased') ?></span><?php } ?>
        </div>
        <div class="px-3 py-2">
            <div class="row g-2">
                <div class="col-12 col-sm-6 col-xl-3">
                    <label class="form-label small mb-1" for="FirstName<?= $row ?>"><?= gettext('First') ?></label>
                    <input name="FirstName<?= $row ?>" id="FirstName<?= $row ?>" type="text" value="<?= InputUtils::escapeAttribute($member['firstName']) ?>" class="form-control form-control-sm">
                    <?php $fieldError($memberErrors['firstName'] ?? null); ?>
                </div>
                <div class="col-12 col-sm-6 col-xl-2">
                    <label class="form-label small mb-1" for="MiddleName<?= $row ?>"><?= gettext('Middle') ?></label>
                    <input name="MiddleName<?= $row ?>" id="MiddleName<?= $row ?>" type="text" value="<?= InputUtils::escapeAttribute($member['middleName']) ?>" class="form-control form-control-sm">
                </div>
                <div class="col-12 col-sm-6 col-xl-3">
                    <label class="form-label small mb-1" for="LastName<?= $row ?>"><?= gettext('Last') ?></label>
                    <input name="LastName<?= $row ?>" id="LastName<?= $row ?>" type="text" value="<?= InputUtils::escapeAttribute($member['lastName']) ?>" class="form-control form-control-sm">
                </div>
                <div class="col-4 col-sm-2 col-xl-1">
                    <label class="form-label small mb-1" for="Suffix<?= $row ?>"><?= gettext('Suffix') ?></label>
                    <input name="Suffix<?= $row ?>" id="Suffix<?= $row ?>" type="text" value="<?= InputUtils::escapeAttribute($member['suffix']) ?>" class="form-control form-control-sm" maxlength="50">
                </div>
                <div class="col-8 col-sm-4 col-xl-2">
                    <label class="form-label small mb-1" for="Gender<?= $row ?>"><?= gettext('Gender') ?></label>
                    <select name="Gender<?= $row ?>" id="Gender<?= $row ?>" class="form-select form-select-sm">
                        <option value="0" <?= $member['gender'] === 0 ? 'selected' : '' ?>>-</option>
                        <option value="1" <?= $member['gender'] === 1 ? 'selected' : '' ?>><?= gettext('Male') ?></option>
                        <option value="2" <?= $member['gender'] === 2 ? 'selected' : '' ?>><?= gettext('Female') ?></option>
                    </select>
                </div>
            </div>
            <div class="row g-2 mt-0">
                <div class="col-12 col-sm-6 col-xl-3">
                    <label class="form-label small mb-1" for="Role<?= $row ?>"><?= gettext('Role') ?></label>
                    <select name="Role<?= $row ?>" id="Role<?= $row ?>" class="form-select form-select-sm">
                        <option value="0" <?= (int) $member['roleId'] === 0 ? 'selected' : '' ?>>-</option>
                        <?php foreach ($familyRoles as $role) { ?>
                            <option value="<?= (int) $role->getOptionId() ?>" <?= (int) $member['roleId'] === (int) $role->getOptionId() ? 'selected' : '' ?>><?= InputUtils::escapeHTML($role->getOptionName()) ?></option>
                        <?php } ?>
                    </select>
                </div>
                <div class="col-5 col-sm-3 col-xl-2">
                    <label class="form-label small mb-1" for="BirthMonth<?= $row ?>"><?= gettext('Birth Month') ?></label>
                    <select name="BirthMonth<?= $row ?>" id="BirthMonth<?= $row ?>" class="form-select form-select-sm">
                        <option value="0" <?= (int) $member['birthMonth'] === 0 ? 'selected' : '' ?>>-</option>
                        <?php foreach ($monthNames as $index => $monthName) { ?>
                            <option value="<?= sprintf('%02d', $index + 1) ?>" <?= (int) $member['birthMonth'] === $index + 1 ? 'selected' : '' ?>><?= $monthName ?></option>
                        <?php } ?>
                    </select>
                </div>
                <div class="col-3 col-sm-2 col-xl-1">
                    <label class="form-label small mb-1" for="BirthDay<?= $row ?>"><?= gettext('Birth Day') ?></label>
                    <select name="BirthDay<?= $row ?>" id="BirthDay<?= $row ?>" class="form-select form-select-sm">
                        <option value="0">-</option>
                        <?php for ($day = 1; $day < 32; $day++) { ?>
                            <option value="<?= sprintf('%02d', $day) ?>" <?= (int) $member['birthDay'] === $day ? 'selected' : '' ?>><?= $day ?></option>
                        <?php } ?>
                    </select>
                </div>
                <div class="col-4 col-sm-2 col-xl-1">
                    <label class="form-label small mb-1" for="BirthYear<?= $row ?>"><?= gettext('Birth Year') ?></label>
                    <input name="BirthYear<?= $row ?>" id="BirthYear<?= $row ?>" type="text" value="<?= $member['birthYear'] === null ? '' : (int) $member['birthYear'] ?>" class="form-control form-control-sm" maxlength="4">
                    <?php $fieldError($memberErrors['birthDate'] ?? null); ?>
                </div>
                <div class="col-12 col-sm-6 col-xl-3">
                    <label class="form-label small mb-1" for="Classification<?= $row ?>"><?= gettext('Classification') ?></label>
                    <select name="Classification<?= $row ?>" id="Classification<?= $row ?>" class="form-select form-select-sm">
                        <option value="0" <?= (int) $member['classificationId'] === 0 ? 'selected' : '' ?>>-</option>
                        <option value="" disabled>-----------------------</option>
                        <?php foreach ($classifications as $classification) { ?>
                            <option value="<?= (int) $classification->getOptionId() ?>" <?= (int) $member['classificationId'] === (int) $classification->getOptionId() ? 'selected' : '' ?>><?= InputUtils::escapeHTML($classification->getOptionName()) ?></option>
                        <?php } ?>
                    </select>
                </div>
                <div class="col-12 col-sm-6 col-xl-2">
                    <label class="form-label small mb-1" for="Grade<?= $row ?>"><?= gettext('Grade') ?></label>
                    <select name="Grade<?= $row ?>" id="Grade<?= $row ?>" class="form-select form-select-sm">
                        <option value="">-</option>
                        <?php foreach (GradeService::names() as $gradeId => $gradeName) { ?>
                            <option value="<?= (int) $gradeId ?>"<?= $member['gradeId'] === $gradeId ? ' selected' : '' ?>><?= InputUtils::escapeHTML($gradeName) ?></option>
                        <?php } ?>
                    </select>
                </div>
                <div class="col-12 col-sm-6 col-xl-2 d-flex align-items-end">
                    <div class="form-check mb-1">
                        <input type="hidden" name="IsGuardianOriginal<?= $row ?>" value="<?= !empty($member['isGuardianOriginal']) ? '1' : '0' ?>">
                        <input class="form-check-input" type="checkbox" name="IsGuardian<?= $row ?>" id="IsGuardian<?= $row ?>" value="1"<?= !empty($member['isGuardian']) ? ' checked' : '' ?>>
                        <label class="form-check-label small" for="IsGuardian<?= $row ?>"><?= gettext('Guardian') ?></label>
                    </div>
                </div>
            </div>
        </div>
    </div>
<?php };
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
                <input type="hidden" name="OriginalLatitude" value="<?= InputUtils::escapeAttribute($form['originalLatitude']) ?>">
                <input type="hidden" name="OriginalLongitude" value="<?= InputUtils::escapeAttribute($form['originalLongitude']) ?>">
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
            <div class="row">
                <?php foreach ([['Facebook', MessengerLinks::label('Facebook'), MessengerLinks::NETWORKS['Facebook']['icon'], 'facebook'], ['Telegram', MessengerLinks::label('Telegram'), MessengerLinks::NETWORKS['Telegram']['icon'], 'telegram'], ['Max', MessengerLinks::label('Max'), MessengerLinks::NETWORKS['Max']['icon'], 'max'], ['VK', MessengerLinks::label('VK'), MessengerLinks::NETWORKS['VK']['icon'], 'vk']] as [$socialField, $socialLabel, $socialIcon, $socialKey]) { ?>
                    <div class="mb-3 col-12 col-sm-6 col-md-4">
                        <label for="<?= $socialField ?>"><?= $socialLabel ?>:</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="<?= $socialIcon ?>"></i></span>
                            <input type="text" name="<?= $socialField ?>" id="<?= $socialField ?>"
                                value="<?= InputUtils::escapeAttribute($form[$socialKey]) ?>"
                                maxlength="<?= MessengerLinks::MAX_LENGTH ?>" class="form-control">
                        </div>
                    </div>
                <?php } ?>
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
    <?php if (SystemConfig::getBooleanValue('bUseDonationEnvelopes') && AuthenticationManager::getCurrentUser()->isFinanceEnabled()) { ?>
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
                        <?php $fieldError($errors['envelope'] ?? null); ?>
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
                <?php if (!empty($skippedCustomFields)) { ?>
                    <div class="alert alert-warning mb-3">
                        <i class="fa-solid fa-triangle-exclamation"></i>
                        <?= gettext('A custom field could not be loaded and is not shown here. Its saved values are unchanged.') ?>
                        <?php $skippedNames = array_filter(array_column($skippedCustomFields, 'name'));
                        if ($skippedNames !== []) { ?>
                            (<?= InputUtils::escapeHTML(implode(', ', $skippedNames)) ?>)
                        <?php } ?>
                    </div>
                <?php } ?>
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
                <div id="familyMembersList">
                <?php foreach ($members as $row => $member) {
                    $memberBlock($row, $member, $errors['members'][$row] ?? []);
                } ?>
                </div>
                <?php if ($isNew) { ?>
                <template id="familyMemberTemplate"><?php $memberBlock('__row__', familyEditorBlankMember(), []); ?></template>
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
                        value="<?= InputUtils::escapeAttribute($form['externalId']) ?>">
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
