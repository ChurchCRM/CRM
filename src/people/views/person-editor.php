<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\EnvelopeService;
use ChurchCRM\Service\GradeService;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\CustomFieldUtils;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\MessengerLinks;
use ChurchCRM\Utils\MiscUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$fieldError = static function (string $key) use ($errors): void {
    if (($errors[$key] ?? '') !== '') {
        echo '<span class="text-danger small">' . InputUtils::escapeHTML($errors[$key]) . '</span>';
    }
};
$labelFor = static function (string $text, bool $familyHasValue): string {
    return $familyHasValue ? '<span class="text-danger">' . $text . '</span>' : $text;
};
$familyId = (int) $form['familyId'];
$birthMonth = (int) $form['birthMonth'];
$birthDay = (int) $form['birthDay'];
$gender = (int) $form['gender'];
?>
<form method="post" action="<?= InputUtils::escapeAttribute($formAction) ?>" name="PersonEditor" id="personEditor">
    <?= CSRFUtils::getTokenInputField() ?>
    <?php if ($hasErrors) { ?>
        <div class="alert alert-danger alert-dismissable">
            <i class="fa-solid fa-ban"></i>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            <?= gettext('Invalid fields or selections. Changes not saved! Please correct and try again!') ?>
        </div>
    <?php } ?>
    <!-- Card 1: Name & Identity -->
    <div class="card clearfix">
        <div class="card-header d-flex align-items-center">
            <h3 class="card-title"><?= gettext('Name & Identity') ?></h3>
        </div>
        <div class="card-body">
            <div class="row">
                <div class="mb-3 col-12 col-sm-6 col-md-2">
                    <label for="Title"><?= gettext('Title') ?>:</label>
                    <input type="text" name="Title" id="Title"
                        value="<?= InputUtils::escapeAttribute($form['title']) ?>"
                        class="form-control" placeholder="<?= gettext('Mr., Mrs., Dr.') ?>">
                </div>
                <div class="mb-3 col-12 col-sm-6 col-md-3">
                    <label for="FirstName"><?= gettext('First Name') ?>:</label>
                    <input type="text" name="FirstName" id="FirstName"
                        value="<?= InputUtils::escapeAttribute($form['firstName']) ?>"
                        class="form-control">
                </div>
                <div class="mb-3 col-12 col-sm-6 col-md-2">
                    <label for="MiddleName"><?= gettext('Middle') ?>:</label>
                    <input type="text" name="MiddleName" id="MiddleName"
                        value="<?= InputUtils::escapeAttribute($form['middleName']) ?>"
                        class="form-control">
                </div>
                <div class="mb-3 col-12 col-sm-6 col-md-3">
                    <label for="LastName"><?= gettext('Last Name') ?>:</label>
                    <input type="text" name="LastName" id="LastName"
                        value="<?= InputUtils::escapeAttribute($form['lastName']) ?>"
                        class="form-control">
                    <?php $fieldError('lastName'); ?>
                </div>
                <div class="mb-3 col-6 col-sm-4 col-md-1">
                    <label for="Suffix"><?= gettext('Suffix') ?>:</label>
                    <input type="text" name="Suffix" id="Suffix"
                        value="<?= InputUtils::escapeAttribute($form['suffix']) ?>"
                        placeholder="<?= gettext('Jr., Sr.') ?>" class="form-control">
                </div>
                <div class="mb-3 col-6 col-sm-4 col-md-1">
                    <label for="Gender"><?= gettext('Gender') ?>:</label>
                    <select id="Gender" name="Gender" class="form-select">
                        <option value="0">-</option>
                        <option value="1" <?= $gender === 1 ? 'selected' : '' ?>><?= gettext('M') ?></option>
                        <option value="2" <?= $gender === 2 ? 'selected' : '' ?>><?= gettext('F') ?></option>
                    </select>
                </div>
            </div>
        </div>
    </div>

    <!-- Card 2: Birth & Family -->
    <div class="card clearfix">
        <div class="card-header d-flex align-items-center">
            <h3 class="card-title"><?= gettext('Birth & Family') ?></h3>
        </div>
        <div class="card-body">
            <div class="row">
                <div class="mb-3 col-12 col-sm-6 col-md-2">
                    <label for="BirthMonth"><?= gettext('Birth Month') ?>:</label>
                    <select id="BirthMonth" name="BirthMonth" class="form-select">
                        <option value="0" <?= $birthMonth === 0 ? 'selected' : '' ?>>-</option>
                        <?php foreach ([gettext('Jan'), gettext('Feb'), gettext('Mar'), gettext('Apr'), gettext('May'), gettext('Jun'), gettext('Jul'), gettext('Aug'), gettext('Sep'), gettext('Oct'), gettext('Nov'), gettext('Dec')] as $index => $monthName) {
                            $month = $index + 1; ?>
                            <option value="<?= sprintf('%02d', $month) ?>" <?= $birthMonth === $month ? 'selected' : '' ?>><?= $monthName ?></option>
                        <?php } ?>
                    </select>
                </div>
                <div class="mb-3 col-6 col-sm-4 col-md-1">
                    <label for="BirthDay"><?= gettext('Day') ?>:</label>
                    <select id="BirthDay" name="BirthDay" class="form-select">
                        <option value="0">-</option>
                        <?php for ($x = 1; $x < 32; $x++) { ?>
                            <option value="<?= sprintf('%02d', $x) ?>" <?= $birthDay === $x ? 'selected' : '' ?>><?= $x ?></option>
                        <?php } ?>
                    </select>
                </div>
                <div class="mb-3 col-6 col-sm-4 col-md-1">
                    <label for="BirthYear"><?= gettext('Year') ?>:</label>
                    <input type="text" id="BirthYear" name="BirthYear" value="<?= $form['birthYear'] === null ? '' : (int) $form['birthYear'] ?>"
                        maxlength="4" placeholder="YYYY" class="form-control">
                    <?php $fieldError('birthYear'); ?>
                    <?php $fieldError('birthDate'); ?>
                </div>
                <div class="mb-3 col-6 col-sm-4 col-md-1">
                    <label for="HideAge"><?= gettext('Hide Age') ?></label>
                    <div class="form-check mt-2">
                        <input type="checkbox" class="form-check-input" id="HideAge" name="HideAge" value="1" <?= $form['hideAge'] ? 'checked' : '' ?>>
                    </div>
                </div>
                <div class="mb-3 col-12 col-sm-6 col-md-4">
                    <label for="familyId"><?= gettext('Family') ?>:</label>
                    <select name="Family" id="familyId" class="form-select">
                        <option value="0" selected><?= gettext('Unassigned') ?></option>
                        <option value="-1" <?= $familyId === -1 ? 'selected' : '' ?>><?= gettext('Create a new family (using last name)') ?></option>
                        <option value="" disabled>-----------------------</option>
                        <?php foreach ($families as $familyOption) {
                            $optionId = (int) $familyOption->getId(); ?>
                            <option value="<?= $optionId ?>" <?= $familyId === $optionId ? 'selected' : '' ?>><?= InputUtils::escapeHTML($familyOption->getName()) ?>&nbsp;<?= InputUtils::escapeHTML(MiscUtils::formatAddressLine($familyOption->getAddress1(), $familyOption->getCity(), $familyOption->getState())) ?><?= $familyOption->isActive() ? '' : ' (' . InputUtils::escapeHTML(gettext('Inactive')) . ')' ?></option>
                        <?php } ?>
                    </select>
                </div>
                <div class="mb-3 col-12 col-sm-6 col-md-3">
                    <label for="FamilyRole"><?= gettext('Family Role') ?>:</label>
                    <select name="FamilyRole" id="FamilyRole" class="form-select">
                        <option value="0">-</option>
                        <option value="" disabled>-----------------------</option>
                        <?php foreach ($familyRoles as $role) { ?>
                            <option value="<?= (int) $role->getOptionId() ?>" <?= (int) $form['familyRoleId'] === (int) $role->getOptionId() ? 'selected' : '' ?>><?= InputUtils::escapeHTML($role->getOptionName()) ?></option>
                        <?php } ?>
                    </select>
                </div>
                <div class="mb-3 col-12 col-sm-6 col-md-3">
                    <label for="Grade"><?= gettext('Grade') ?>:</label>
                    <select name="Grade" id="Grade" class="form-select">
                        <option value="">-</option>
                        <?php foreach (GradeService::names() as $gradeId => $gradeName) { ?>
                            <option value="<?= (int) $gradeId ?>" <?= $form['gradeId'] === $gradeId ? ' selected' : '' ?>><?= InputUtils::escapeHTML($gradeName) ?></option>
                        <?php } ?>
                    </select>
                </div>
                <div class="mb-3 col-12">
                    <div class="form-check">
                        <input type="hidden" name="IsGuardianOriginal" value="<?= !empty($form['isGuardianOriginal']) ? '1' : '0' ?>">
                        <input type="checkbox" class="form-check-input" id="IsGuardian" name="IsGuardian" value="1"<?= !empty($form['isGuardian']) ? ' checked' : '' ?>>
                        <label class="form-check-label" for="IsGuardian"><?= gettext('Pre-approved guardian (highlighted at kiosk check-out)') ?></label>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <?php if ($canAssignGroups) { ?>
        <div class="card clearfix">
            <div class="card-header d-flex align-items-center">
                <h3 class="card-title"><?= gettext('Group Assignment') ?></h3>
            </div>
            <div class="card-body">
                <div class="mb-3">
                    <label for="groupIds"><?= gettext('Groups') ?>:</label>
                    <select name="GroupIds[]" id="groupIds" class="form-select" multiple>
                        <?php foreach ($availableGroups as $group) {
                            $groupId = (int) $group->getId(); ?>
                            <option value="<?= $groupId ?>" <?= in_array($groupId, $selectedGroupIds, true) ? 'selected' : '' ?>><?= InputUtils::escapeHTML($group->getName()) ?></option>
                        <?php } ?>
                    </select>
                    <div class="form-text"><?= gettext('Select one or more groups for this person.') ?></div>
                </div>
            </div>
        </div>
    <?php } ?>

    <?php
    // A family member uses the family's address. One who kept their own address from before
    // joining is mailed there, so staff always see it to correct or clear it; bHidePersonAddress
    // covers only people without a family.
    $ownAddressInFamily = $familyId !== 0 && trim((string) $form['address1']) !== '';
    // A saved record keeps a blank state or country blank; only a new person starts on the defaults.
    $defaultState = $isNew ? SystemConfig::getValue('sDefaultState') : '';
    $defaultCountry = $isNew ? SystemConfig::getValue('sDefaultCountry') : '';
    if ($ownAddressInFamily || ($familyId === 0 && !SystemConfig::getBooleanValue('bHidePersonAddress'))) { ?>
        <div class="card clearfix" id="person-editor-address-card">
            <div class="card-header d-flex align-items-center">
                <h3 class="card-title"><?= gettext('Address') ?></h3>
            </div>
            <div class="card-body">
                <?php if ($ownAddressInFamily) { ?>
                    <p class="text-secondary" data-cy="own-address-in-family"><?= gettext("This person has their own address, which is used instead of the family's mailing address. Clear Address 1 and save to clear all own address fields and use the family's.") ?></p>
                <?php } ?>
                <div class="row">
                    <div class="mb-3 col-12 col-md-6">
                        <label for="Address1"><?= $labelFor(gettext('Address') . ' 1:', $familyFields['address1']) ?></label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fa-solid fa-location-dot"></i></span>
                            <input type="text" name="Address1" id="Address1"
                                value="<?= InputUtils::escapeAttribute($form['address1']) ?>"
                                maxlength="250" class="form-control">
                        </div>
                    </div>
                    <div class="mb-3 col-12 col-md-6">
                        <label for="Address2"><?= $labelFor(gettext('Address') . ' 2:', $familyFields['address2']) ?></label>
                        <input type="text" name="Address2" id="Address2"
                            value="<?= InputUtils::escapeAttribute($form['address2']) ?>"
                            maxlength="250" class="form-control">
                    </div>
                </div>
                <div class="row">
                    <div class="mb-3 col-12 col-sm-6 col-md-4">
                        <label for="City"><?= $labelFor(gettext('City') . ':', $familyFields['city']) ?></label>
                        <input type="text" name="City" id="City"
                            value="<?= InputUtils::escapeAttribute($form['city']) ?>"
                            class="form-control">
                    </div>
                    <div id="stateOptionDiv" class="mb-3 col-12 col-sm-6 col-md-3">
                        <label for="State"><?= $labelFor(gettext('State') . ':', $familyFields['state']) ?></label>
                        <select id="State" name="State" class="form-select" data-user-selected="<?= InputUtils::escapeAttribute($form['state']) ?>" data-system-default="<?= InputUtils::escapeAttribute($defaultState) ?>">
                        </select>
                    </div>
                    <div id="stateInputDiv" class="mb-3 col-12 col-sm-6 col-md-3 d-none">
                        <label for="StateTextbox"><?= gettext('State (Other)') ?>:</label>
                        <input type="text" name="StateTextbox" id="StateTextbox"
                            value="<?= InputUtils::escapeAttribute($form['state']) ?>"
                            maxlength="30" class="form-control">
                    </div>
                    <div class="mb-3 col-12 col-sm-6 col-md-2">
                        <label for="Zip"><?= $labelFor(gettext('ZIP Code') . ':', $familyFields['zip']) ?></label>
                        <input type="text" name="Zip" id="Zip" class="form-control<?= SystemConfig::getBooleanValue('bForceUppercaseZip') ? ' text-uppercase' : '' ?>"
                            value="<?= InputUtils::escapeAttribute($form['zip']) ?>"
                            maxlength="10">
                    </div>
                    <div class="mb-3 col-12 col-sm-6 col-md-3">
                        <label for="Country"><?= $labelFor(gettext('Country') . ':', $familyFields['country']) ?></label>
                        <select id="Country" name="Country" class="form-select" data-user-selected="<?= InputUtils::escapeAttribute($form['country']) ?>" data-system-default="<?= InputUtils::escapeAttribute($defaultCountry) ?>">
                        </select>
                    </div>
                </div>
            </div>
        </div>
    <?php } else {
        $hiddenCity = $isNew ? '' : $form['city'];
        $hiddenState = $isNew ? '' : $form['state'];
        $hiddenZip = $isNew ? '' : $form['zip'];
        $hiddenCountry = $isNew ? '' : $form['country'];
        ?>
        <input type="hidden" name="Address1" value="<?= InputUtils::escapeAttribute($form['address1']) ?>">
        <input type="hidden" name="Address2" value="<?= InputUtils::escapeAttribute($form['address2']) ?>">
        <input type="hidden" name="City" value="<?= InputUtils::escapeAttribute($hiddenCity) ?>">
        <input type="hidden" name="State" value="<?= InputUtils::escapeAttribute($hiddenState) ?>">
        <input type="hidden" name="StateTextbox" value="<?= InputUtils::escapeAttribute($hiddenState) ?>">
        <input type="hidden" name="Zip" value="<?= InputUtils::escapeAttribute($hiddenZip) ?>">
        <input type="hidden" name="Country" value="<?= InputUtils::escapeAttribute($hiddenCountry) ?>">
    <?php } ?>

    <!-- Card 3: Contact Information -->
    <div class="card clearfix">
        <div class="card-header d-flex align-items-center">
            <h3 class="card-title"><?= gettext('Contact Information') ?></h3>
        </div>
        <div class="card-body">
            <div class="row">
                <div class="col-12 col-md-6">
                    <?php foreach ([
                        ['HomePhone', gettext('Home Phone'), 'fa-house', 'sPhoneFormat', $familyFields['homePhone']],
                        ['CellPhone', gettext('Mobile Phone'), 'fa-mobile-screen', 'sPhoneFormatCell', false],
                        ['WorkPhone', gettext('Work Phone'), 'fa-building', 'sPhoneFormatWithExt', false],
                    ] as [$phoneField, $phoneLabel, $phoneIcon, $phoneFormat, $familyHasPhone]) {
                        $phoneKey = lcfirst($phoneField); ?>
                        <div class="mb-3">
                            <label for="<?= $phoneField ?>"><?= $labelFor($phoneLabel . ':', $familyHasPhone) ?></label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fa-solid <?= $phoneIcon ?>"></i></span>
                                <input type="tel" name="<?= $phoneField ?>" id="<?= $phoneField ?>"
                                    value="<?= InputUtils::escapeAttribute($form[$phoneKey]) ?>"
                                    maxlength="30" class="form-control"
                                    data-phone-mask='{"mask":"<?= InputUtils::escapeAttribute(SystemConfig::getValue($phoneFormat)) ?>"}'>
                                <span class="input-group-text gap-2">
                                    <input class="form-check-input mt-0" type="checkbox" id="NoFormat_<?= $phoneField ?>" name="NoFormat_<?= $phoneField ?>" value="1" <?= $form['noFormat' . $phoneField] ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="NoFormat_<?= $phoneField ?>"><?= gettext('No format') ?></label>
                                </span>
                            </div>
                        </div>
                    <?php } ?>
                </div>

                <div class="col-12 col-md-6">
                    <div class="mb-3">
                        <label for="Email"><?= gettext('Email') ?>:</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fa-solid fa-at"></i></span>
                            <input type="email" name="Email" id="Email"
                                value="<?= InputUtils::escapeAttribute($form['email']) ?>"
                                maxlength="100" class="form-control" <?= $emailLocked ? ' readonly aria-describedby="EmailHint"' : ($emailHint !== '' ? ' aria-describedby="EmailHint"' : '') ?>>
                        </div>
                        <?php if ($emailHint !== '') { ?>
                            <div class="form-text" id="EmailHint"><?= InputUtils::escapeHTML($emailHint) ?></div>
                        <?php } ?>
                        <?php $fieldError('email'); ?>
                    </div>
                    <div class="mb-3">
                        <label for="WorkEmail"><?= gettext('Work / Other Email') ?>:</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fa-solid fa-briefcase"></i></span>
                            <input type="email" name="WorkEmail" id="WorkEmail"
                                value="<?= InputUtils::escapeAttribute($form['workEmail']) ?>"
                                maxlength="100" class="form-control">
                        </div>
                        <?php $fieldError('workEmail'); ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Card 4: Social Media -->
    <div class="card clearfix">
        <div class="card-header d-flex align-items-center">
            <h3 class="card-title"><?= gettext('Social Media') ?></h3>
        </div>
        <div class="card-body">
            <div class="row">
                <?php foreach ([['Facebook', MessengerLinks::label('Facebook'), 'fa-brands fa-facebook', 'facebook'], ['Twitter', 'X', 'fa-brands fa-x-twitter', 'twitter'], ['LinkedIn', 'LinkedIn', 'fa-brands fa-linkedin', 'linkedIn'], ['Telegram', MessengerLinks::label('Telegram'), MessengerLinks::NETWORKS['Telegram']['icon'], 'telegram'], ['Max', MessengerLinks::label('Max'), MessengerLinks::NETWORKS['Max']['icon'], 'max'], ['VK', MessengerLinks::label('VK'), MessengerLinks::NETWORKS['VK']['icon'], 'vk']] as [$socialField, $socialLabel, $socialIcon, $socialKey]) { ?>
                    <div class="mb-3 col-12 col-sm-6 col-md-4">
                        <label for="<?= $socialField ?>"><?= $socialLabel ?>:</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="<?= $socialIcon ?>"></i></span>
                            <input type="text" name="<?= $socialField ?>" id="<?= $socialField ?>"
                                value="<?= InputUtils::escapeAttribute($form[$socialKey]) ?>"
                                maxlength="<?= in_array($socialField, ['Telegram', 'Max', 'VK'], true) ? MessengerLinks::MAX_LENGTH : 50 ?>" class="form-control">
                        </div>
                    </div>
                <?php } ?>
            </div>
        </div>
    </div>

    <!-- Card 5: Church Membership -->
    <div class="card clearfix">
        <div class="card-header d-flex align-items-center">
            <h3 class="card-title"><?= gettext('Church Membership') ?></h3>
        </div>
        <div class="card-body">
            <div class="row">
                <div class="mb-3 col-12 col-sm-6 col-md-3">
                    <label for="Classification"><?= gettext('Classification') ?>:</label>
                    <select id="Classification" name="Classification" class="form-select">
                        <option value="0">-</option>
                        <option value="" disabled>-----------------------</option>
                        <?php foreach ($classifications as $classification) { ?>
                            <option value="<?= (int) $classification->getOptionId() ?>" <?= (int) $form['classificationId'] === (int) $classification->getOptionId() ? 'selected' : '' ?>><?= InputUtils::escapeHTML($classification->getOptionName()) ?></option>
                        <?php } ?>
                    </select>
                </div>
                <div class="mb-3 col-12 col-sm-6 col-md-3">
                    <label for="MembershipDate"><?= gettext('Membership Date') ?>:</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fa-solid fa-calendar"></i></span>
                        <input type="text" name="MembershipDate" id="MembershipDate" class="form-control date-picker"
                            value="<?= InputUtils::escapeAttribute(DateTimeUtils::formatForDatePicker($form['membershipDate'])) ?>" maxlength="10"
                            placeholder="<?= InputUtils::escapeAttribute(DateTimeUtils::datePickerFormat()) ?>">
                    </div>
                    <?php $fieldError('membershipDate'); ?>
                </div>
                <?php if (!SystemConfig::getBooleanValue('bHideFriendDate')) { ?>
                    <div class="mb-3 col-12 col-sm-6 col-md-3">
                        <label for="FriendDate"><?= gettext('Friend Date') ?>:</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="fa-solid fa-handshake"></i></span>
                            <input type="text" name="FriendDate" id="FriendDate" class="form-control date-picker"
                                value="<?= InputUtils::escapeAttribute(DateTimeUtils::formatForDatePicker($form['friendDate'])) ?>" maxlength="10"
                                placeholder="<?= InputUtils::escapeAttribute(DateTimeUtils::datePickerFormat()) ?>">
                        </div>
                        <?php $fieldError('friendDate'); ?>
                    </div>
                <?php } ?>
                <div class="mb-3 col-12 col-sm-6 col-md-3">
                    <label class="form-label d-block"><?= gettext('Deceased') ?></label>
                    <div class="form-check mt-2">
                        <input type="checkbox" class="form-check-input" id="IsDeceased" name="IsDeceased"
                            value="1" <?= $form['isDeceased'] ? 'checked' : '' ?>>
                        <label class="form-check-label" for="IsDeceased"><?= gettext('This person is deceased.') ?></label>
                    </div>
                    <div class="input-group mt-2<?= $form['isDeceased'] ? '' : ' d-none' ?>" id="DeceasedDateGroup">
                        <span class="input-group-text"><i class="fa-solid fa-cross"></i></span>
                        <input type="text" name="DateDeceased" id="DateDeceased" class="form-control date-picker"
                            value="<?= InputUtils::escapeAttribute(DateTimeUtils::formatForDatePicker($form['dateDeceased'])) ?>" maxlength="10"
                            placeholder="<?= InputUtils::escapeAttribute(DateTimeUtils::datePickerFormat()) ?>">
                    </div>
                    <?php $fieldError('dateDeceased'); ?>
                </div>
            </div>
        </div>
    </div>
    <?php
    $customPhoneFields = [];
    if ($hasCustomFields) { ?>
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
                    $fieldId = $customField->getId();
                    $typeId = (int) $customField->getTypeId();
                    $special = $customField->getSpecial();
                    if ($typeId === 11) {
                        $special = null;
                        $customPhoneFields[] = ['checkboxName' => $fieldId . 'noformat', 'inputName' => $fieldId];
                    } ?>
                    <div class="row"><div class="mb-3 col-12 col-md-6">
                        <label for="<?= InputUtils::escapeAttribute($fieldId) ?>"><?= InputUtils::escapeHTML($customField->getName()) ?></label>
                        <?php CustomFieldUtils::renderForm($typeId, $fieldId, trim((string) ($customValues[$fieldId] ?? '')), $special, $firstPass); ?>
                        <?php if (!empty($customErrors[$fieldId])) { ?>
                            <span class="text-danger small"><?= InputUtils::escapeHTML($customErrors[$fieldId]) ?></span>
                        <?php } ?>
                    </div></div>
                <?php } ?>
            </div>
        </div>
    <?php } ?>
    <?php if (EnvelopeService::personEnvelopesEnabled() && AuthenticationManager::getCurrentUser()->isFinanceEnabled()) { ?>
    <div class="card clearfix" id="envelope-info">
        <div class="card-header d-flex align-items-center">
            <h3 class="card-title"><?= gettext('Envelope Info') ?></h3>
        </div>
        <div class="card-body">
            <div class="row">
                <div class="mb-3 col-12 col-sm-6 col-md-4">
                    <label for="EnvID"><?= gettext('Envelope Number') ?>:</label>
                    <div class="input-group">
                        <span class="input-group-text"><i class="fa-solid fa-envelope-open-text"></i></span>
                        <input type="text" id="EnvID" name="EnvID" class="form-control" value="<?= InputUtils::escapeAttribute((string) $form['envelope']) ?>" inputmode="numeric" maxlength="7">
                        <input type="hidden" name="originalEnvID" value="<?= InputUtils::escapeAttribute((string) ($form['envelopeOriginal'] ?? $form['envelope'])) ?>">
                    </div>
                    <?php if (($errors['envelope'] ?? '') !== '') { ?>
                        <span class="text-danger small" id="EnvIDError"><?= InputUtils::escapeHTML($errors['envelope']) ?></span>
                    <?php } ?>
                </div>
            </div>
        </div>
    </div>
    <?php } ?>
    <div class="card clearfix mt-3" id="external-id-card">
        <div class="card-body">
            <div class="row">
                <div class="col-12 col-sm-6 col-md-4">
                    <label for="ExternalID"><?= gettext('External ID') ?>:</label>
                    <input type="text" name="ExternalID" id="ExternalID" class="form-control"
                        value="<?= InputUtils::escapeAttribute($form['externalId']) ?>">
                    <?php if (($errors['externalId'] ?? '') !== '') { ?>
                        <span class="text-danger small" id="ExternalIDError"><?= InputUtils::escapeHTML($errors['externalId']) ?></span>
                    <?php } ?>
                </div>
            </div>
        </div>
    </div>

    <div class="d-flex gap-2 mt-4">
        <button type="submit" name="PersonSubmit" class="btn btn-success flex-grow-1">
            <i class="fa-solid fa-check me-2"></i><?= gettext('Save') ?>
        </button>
        <?php if ($canAddRecords) { ?>
            <button type="submit" name="PersonSubmitAndAdd" class="btn btn-info flex-grow-1">
                <i class="fa-solid fa-user-plus me-2"></i><?= gettext('Save and Add') ?>
            </button>
        <?php } ?>
        <a href="<?= InputUtils::escapeAttribute($cancelUrl) ?>" class="btn btn-secondary">
            <i class="fa-solid fa-xmark me-2"></i><?= gettext('Cancel') ?>
        </a>
    </div>
</form>

<script nonce="<?= SystemURLs::getCSPNonce() ?>">window.CRM.personEditor = <?= InputUtils::jsonEncodeForScript(['customPhoneFields' => $customPhoneFields]) ?>;</script>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/dropdown-manager.min.js') ?>"></script>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/people-person-editor.min.js') ?>"></script>

<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
