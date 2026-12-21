<?php
/**
 * View: /people/family/wizard — the guided Add Family wizard.
 *
 * Variables injected by the route handler:
 *   $familyProperties ObjectCollection<Property>|array family-class properties; empty without Edit Records
 *   $customFields     list<FamilyCustomMaster> fields the user may see
 *   $canAddNotes      bool
 *   $wizardConfig     array  roles, classifications, grades, groups, address defaults, CSRF token
 */

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\CustomFieldUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\view\PageHeader;

$rootPath = SystemURLs::getRootPath();
$sPageHeaderButtons = PageHeader::buttons([
    ['label' => gettext('Use the full editor'), 'url' => '/people/family/new', 'icon' => 'fa-pen-to-square', 'class' => 'btn-outline-secondary', 'adminOnly' => false],
]);
require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$hasGroups = $wizardConfig['groups'] !== [];
$hasExtras = count($familyProperties) > 0 || $customFields !== [] || $canAddNotes;
$steps = [
    'family' => [gettext('Family'), 'fa-people-roof'],
    'address' => [gettext('Address'), 'fa-location-dot'],
    'members' => [gettext('Members'), 'fa-users'],
];
if ($hasGroups) {
    $steps['groups'] = [gettext('Groups'), 'fa-user-group'];
}
$steps['extras'] = [gettext('Details'), 'fa-tags'];
$steps['review'] = [gettext('Review'), 'fa-check'];
?>

<div class="container-xl" id="family-wizard">
    <ul class="steps steps-counter steps-blue mb-4" id="family-wizard-steps">
        <?php foreach (array_keys($steps) as $index => $stepKey): ?>
        <li class="step-item<?= $index === 0 ? ' active' : '' ?>" data-step-nav="<?= $stepKey ?>">
            <a href="#" class="text-reset" data-step-link="<?= $stepKey ?>"><?= $steps[$stepKey][0] ?></a>
        </li>
        <?php endforeach; ?>
    </ul>

    <div class="alert alert-danger d-none" id="family-wizard-errors" role="alert"></div>

    <form id="family-wizard-form" novalidate>
        <!-- Step: Family -->
        <section class="card mb-3" data-step="family">
            <div class="card-header"><h3 class="card-title"><i class="fa-solid fa-people-roof me-2"></i><?= gettext('Family') ?></h3></div>
            <div class="card-body">
                <div class="row">
                    <div class="col-12 col-md-6 mb-3">
                        <label class="form-label required" for="wizard-family-name"><?= gettext('Family Name') ?></label>
                        <input type="text" class="form-control" id="wizard-family-name" data-field="family.name" maxlength="50" required autofocus>
                        <div class="form-text"><?= gettext('Members without a last name get this one.') ?></div>
                    </div>
                    <div class="col-12 col-md-6 mb-3">
                        <label class="form-label" for="wizard-family-homePhone"><?= gettext('Home Phone') ?></label>
                        <input type="tel" class="form-control" id="wizard-family-homePhone" data-field="family.homePhone" maxlength="30">
                    </div>
                    <div class="col-12 col-md-6 mb-3">
                        <label class="form-label" for="wizard-family-weddingDate"><?= gettext('Wedding Date') ?></label>
                        <input type="date" class="form-control" id="wizard-family-weddingDate" data-field="family.weddingDate">
                    </div>
                    <div class="col-12 col-md-6 mb-3">
                        <label class="form-label" for="wizard-family-externalId"><?= gettext('External ID') ?></label>
                        <input type="text" class="form-control" id="wizard-family-externalId" data-field="family.externalId" maxlength="50">
                    </div>
                    <div class="col-12">
                        <label class="form-check">
                            <input type="checkbox" class="form-check-input" id="wizard-family-sendNewsletter" data-field="family.sendNewsletter" checked>
                            <span class="form-check-label"><?= gettext('Send Newsletter') ?></span>
                        </label>
                    </div>
                </div>
            </div>
        </section>

        <!-- Step: Address -->
        <section class="card mb-3 d-none" data-step="address">
            <div class="card-header"><h3 class="card-title"><i class="fa-solid fa-location-dot me-2"></i><?= gettext('Address') ?></h3></div>
            <div class="card-body">
                <div class="row" data-address="primary">
                    <div class="col-12 mb-3">
                        <label class="form-label" for="wizard-family-address1"><?= gettext('Address') ?> 1</label>
                        <input type="text" class="form-control" id="wizard-family-address1" data-field="family.address1" maxlength="250">
                    </div>
                    <div class="col-12 mb-3">
                        <label class="form-label" for="wizard-family-address2"><?= gettext('Address') ?> 2</label>
                        <input type="text" class="form-control" id="wizard-family-address2" data-field="family.address2" maxlength="250">
                    </div>
                    <div class="col-12 col-md-6 mb-3">
                        <label class="form-label" for="wizard-family-city"><?= gettext('City') ?></label>
                        <input type="text" class="form-control" id="wizard-family-city" data-field="family.city" maxlength="50">
                    </div>
                    <div class="col-12 col-md-6 mb-3">
                        <label class="form-label" for="wizard-family-country"><?= gettext('Country') ?></label>
                        <select class="form-select" id="wizard-family-country" data-field="family.country" data-state-target="wizard-family-state"></select>
                    </div>
                    <div class="col-12 col-md-6 mb-3">
                        <label class="form-label" for="wizard-family-state"><?= gettext('State') ?></label>
                        <input type="text" class="form-control" id="wizard-family-state" data-field="family.state" maxlength="30">
                    </div>
                    <div class="col-12 col-md-6 mb-3">
                        <label class="form-label" for="wizard-family-zip"><?= gettext('Zip') ?></label>
                        <input type="text" class="form-control" id="wizard-family-zip" data-field="family.zip" maxlength="10">
                    </div>
                </div>

                <label class="form-check mt-2">
                    <input type="checkbox" class="form-check-input" id="wizard-second-toggle">
                    <span class="form-check-label"><?= gettext('Add a second address') ?></span>
                </label>
                <div class="row mt-3 d-none" id="wizard-second-address">
                    <div class="col-12 mb-3">
                        <label class="form-label" for="wizard-second-address1"><?= gettext('Address') ?> 1</label>
                        <input type="text" class="form-control" id="wizard-second-address1" data-field="family.secondAddress.address1" maxlength="250">
                    </div>
                    <div class="col-12 mb-3">
                        <label class="form-label" for="wizard-second-address2"><?= gettext('Address') ?> 2</label>
                        <input type="text" class="form-control" id="wizard-second-address2" data-field="family.secondAddress.address2" maxlength="250">
                    </div>
                    <div class="col-12 col-md-6 mb-3">
                        <label class="form-label" for="wizard-second-city"><?= gettext('City') ?></label>
                        <input type="text" class="form-control" id="wizard-second-city" data-field="family.secondAddress.city" maxlength="50">
                    </div>
                    <div class="col-12 col-md-6 mb-3">
                        <label class="form-label" for="wizard-second-country"><?= gettext('Country') ?></label>
                        <select class="form-select" id="wizard-second-country" data-field="family.secondAddress.country" data-state-target="wizard-second-state"></select>
                    </div>
                    <div class="col-12 col-md-6 mb-3">
                        <label class="form-label" for="wizard-second-state"><?= gettext('State') ?></label>
                        <input type="text" class="form-control" id="wizard-second-state" data-field="family.secondAddress.state" maxlength="30">
                    </div>
                    <div class="col-12 col-md-6 mb-3">
                        <label class="form-label" for="wizard-second-zip"><?= gettext('Zip') ?></label>
                        <input type="text" class="form-control" id="wizard-second-zip" data-field="family.secondAddress.zip" maxlength="10">
                    </div>
                    <div class="col-12">
                        <label class="form-check">
                            <input type="checkbox" class="form-check-input" id="wizard-second-isMailing" data-field="family.secondAddress.isMailing">
                            <span class="form-check-label"><?= gettext('Send mail to this address') ?></span>
                        </label>
                    </div>
                </div>
            </div>
        </section>

        <!-- Step: Members -->
        <section class="d-none" data-step="members">
            <div class="d-flex align-items-center mb-3">
                <h3 class="mb-0"><i class="fa-solid fa-users me-2"></i><?= gettext('Members') ?></h3>
                <button type="button" class="btn btn-outline-primary ms-auto" id="wizard-add-member">
                    <i class="fa-solid fa-user-plus me-1"></i><?= gettext('Add Member') ?>
                </button>
            </div>
            <div id="wizard-members"></div>
        </section>

        <?php if ($hasGroups): ?>
        <!-- Step: Groups -->
        <section class="card mb-3 d-none" data-step="groups">
            <div class="card-header"><h3 class="card-title"><i class="fa-solid fa-user-group me-2"></i><?= gettext('Groups') ?></h3></div>
            <div class="card-body">
                <p class="text-secondary"><?= gettext('Add members to groups now, or skip this step.') ?></p>
                <div id="wizard-member-groups"></div>
            </div>
        </section>
        <?php endif; ?>

        <!-- Step: Details -->
        <section class="d-none" data-step="extras">
            <?php if (count($familyProperties) > 0): ?>
            <div class="card mb-3" id="wizard-properties">
                <div class="card-header"><h3 class="card-title"><i class="fa-solid fa-hashtag me-2"></i><?= gettext('Properties') ?></h3></div>
                <div class="card-body">
                    <?php foreach ($familyProperties as $property): ?>
                    <div class="mb-3" data-property-id="<?= (int) $property->getProId() ?>">
                        <label class="form-check">
                            <input type="checkbox" class="form-check-input wizard-property-check" value="<?= (int) $property->getProId() ?>" data-property-name="<?= InputUtils::escapeAttribute($property->getProName()) ?>">
                            <span class="form-check-label"><?= InputUtils::escapeHTML($property->getProName()) ?></span>
                        </label>
                        <?php if ((string) $property->getProPrompt() !== ''): ?>
                        <input type="text" class="form-control form-control-sm mt-1 d-none wizard-property-value" placeholder="<?= InputUtils::escapeAttribute($property->getProPrompt()) ?>" aria-label="<?= InputUtils::escapeAttribute($property->getProPrompt()) ?>">
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($customFields !== []): ?>
            <div class="card mb-3" id="wizard-custom-fields">
                <div class="card-header"><h3 class="card-title"><i class="fa-solid fa-list-check me-2"></i><?= gettext('Custom Fields') ?></h3></div>
                <div class="card-body">
                    <div class="row">
                        <?php foreach ($customFields as $customField): ?>
                        <?php $fieldId = $customField->getField(); ?>
                        <div class="col-12 col-md-6 mb-3" data-custom-field="<?= InputUtils::escapeAttribute($fieldId) ?>" data-custom-label="<?= InputUtils::escapeAttribute($customField->getName()) ?>" data-custom-type="<?= (int) $customField->getTypeId() ?>">
                            <label class="form-label" for="<?= InputUtils::escapeAttribute($fieldId) ?>"><?= InputUtils::escapeHTML($customField->getName()) ?></label>
                            <?php if ((int) $customField->getTypeId() === 2): ?>
                            <input type="date" class="form-control" id="<?= InputUtils::escapeAttribute($fieldId) ?>" name="<?= InputUtils::escapeAttribute($fieldId) ?>">
                            <?php else: ?>
                            <?php CustomFieldUtils::renderForm($customField->getTypeId(), $fieldId, '', $customField->getCustomSpecial(), true); ?>
                            <?php endif; ?>
                            <?php if ((int) $customField->getTypeId() === 10): ?>
                            <div class="invalid-feedback d-none" id="<?= InputUtils::escapeAttribute($fieldId) ?>-error">
                                <?= InputUtils::escapeHTML(sprintf(gettext('Enter an amount up to %1$s with up to two decimal places, using %2$s as the decimal separator.'), '99999999.99', '.')) ?>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($canAddNotes): ?>
            <div class="card mb-3">
                <div class="card-header"><h3 class="card-title"><i class="fa-solid fa-note-sticky me-2"></i><?= gettext('Note') ?></h3></div>
                <div class="card-body">
                    <label class="form-label" for="wizard-note-text"><?= gettext('How did this family find us, or anything staff should know?') ?></label>
                    <textarea class="form-control" id="wizard-note-text" data-field="note.text" rows="3"></textarea>
                    <label class="form-check mt-2">
                        <input type="checkbox" class="form-check-input" id="wizard-note-private" data-field="note.private">
                        <span class="form-check-label"><?= gettext('Private') ?></span>
                    </label>
                </div>
            </div>
            <?php endif; ?>

            <div class="card mb-3">
                <div class="card-body">
                    <label class="form-check mb-0">
                        <input type="checkbox" class="form-check-input" id="wizard-add-to-cart" data-field="addToCart">
                        <span class="form-check-label"><?= gettext('Add the new members to the cart') ?></span>
                    </label>
                    <?php if (!$hasExtras): ?>
                    <div class="form-text"><?= gettext('Photos can be added from the family page after it is created.') ?></div>
                    <?php endif; ?>
                </div>
            </div>
        </section>

        <!-- Step: Review -->
        <section class="card mb-3 d-none" data-step="review">
            <div class="card-header"><h3 class="card-title"><i class="fa-solid fa-check me-2"></i><?= gettext('Review') ?></h3></div>
            <div class="card-body" id="wizard-review"></div>
            <div class="card-footer text-secondary small">
                <?= gettext('After the family is created you land on its page, where you can upload photos, check in to an event or send a verification.') ?>
            </div>
        </section>

        <div class="d-flex flex-wrap gap-2 mb-4">
            <button type="button" class="btn btn-outline-secondary" id="wizard-back" disabled>
                <i class="fa-solid fa-chevron-left me-1"></i><?= gettext('Back') ?>
            </button>
            <a class="btn btn-link link-secondary" href="<?= $rootPath ?>/people/family"><?= gettext('Cancel') ?></a>
            <button type="button" class="btn btn-primary ms-auto" id="wizard-next">
                <?= gettext('Next') ?><i class="fa-solid fa-chevron-right ms-1"></i>
            </button>
            <button type="button" class="btn btn-success ms-auto d-none" id="wizard-create">
                <i class="fa-solid fa-check me-1"></i><?= gettext('Create Family') ?>
            </button>
        </div>
    </form>
</div>

<template id="wizard-member-template">
    <div class="card mb-3 wizard-member">
        <div class="card-header">
            <h3 class="card-title wizard-member-title"></h3>
            <button type="button" class="btn btn-sm btn-ghost-danger ms-auto wizard-remove-member" title="<?= gettext('Remove') ?>">
                <i class="fa-solid fa-trash-can"></i><span class="visually-hidden"><?= gettext('Remove') ?></span>
            </button>
        </div>
        <div class="card-body">
            <div class="row">
                <div class="col-12 col-md-4 mb-3">
                    <label class="form-label required"><?= gettext('First Name') ?></label>
                    <input type="text" class="form-control" data-member-field="firstName" maxlength="50">
                </div>
                <div class="col-12 col-md-4 mb-3">
                    <label class="form-label"><?= gettext('Middle Name') ?></label>
                    <input type="text" class="form-control" data-member-field="middleName" maxlength="50">
                </div>
                <div class="col-8 col-md-3 mb-3">
                    <label class="form-label"><?= gettext('Last Name') ?></label>
                    <input type="text" class="form-control" data-member-field="lastName" maxlength="50">
                </div>
                <div class="col-4 col-md-1 mb-3">
                    <label class="form-label"><?= gettext('Suffix') ?></label>
                    <input type="text" class="form-control" data-member-field="suffix" maxlength="50">
                </div>
                <div class="col-12 col-sm-6 col-md-3 mb-3">
                    <label class="form-label"><?= gettext('Family Role') ?></label>
                    <select class="form-select" data-member-field="roleId"></select>
                </div>
                <div class="col-12 col-sm-6 col-md-3 mb-3">
                    <label class="form-label"><?= gettext('Gender') ?></label>
                    <select class="form-select" data-member-field="gender">
                        <option value="0"><?= gettext('Select Gender') ?></option>
                        <option value="1"><?= gettext('Male') ?></option>
                        <option value="2"><?= gettext('Female') ?></option>
                    </select>
                </div>
                <div class="col-12 col-sm-6 col-md-3 mb-3">
                    <label class="form-label"><?= gettext('Birth Date') ?></label>
                    <input type="date" class="form-control" data-member-field="birthDate">
                    <label class="form-check mt-1 mb-0">
                        <input type="checkbox" class="form-check-input" data-member-field="hideAge">
                        <span class="form-check-label small"><?= gettext('Hide Age') ?></span>
                    </label>
                </div>
                <div class="col-12 col-sm-6 col-md-3 mb-3">
                    <label class="form-label"><?= gettext('Classification') ?></label>
                    <select class="form-select" data-member-field="classificationId"></select>
                </div>
                <div class="col-12 col-sm-6 col-md-4 mb-3">
                    <label class="form-label"><?= gettext('Email') ?></label>
                    <input type="email" class="form-control" data-member-field="email" maxlength="100">
                </div>
                <div class="col-12 col-sm-6 col-md-4 mb-3">
                    <label class="form-label"><?= gettext('Mobile Phone') ?></label>
                    <input type="tel" class="form-control" data-member-field="cellPhone" maxlength="30">
                </div>
                <div class="col-12 col-sm-6 col-md-4 mb-3 wizard-grade-col">
                    <label class="form-label"><?= gettext('Grade') ?></label>
                    <select class="form-select" data-member-field="gradeId"></select>
                </div>
            </div>
        </div>
    </div>
</template>

<script nonce="<?= SystemURLs::getCSPNonce() ?>">window.CRM.familyWizard = <?= InputUtils::jsonEncodeForScript($wizardConfig) ?>;</script>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/people-family-wizard.min.js') ?>" nonce="<?= SystemURLs::getCSPNonce() ?>"></script>
<?php
require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
