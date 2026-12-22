<?php
/**
 * View: /people/person/wizard — the guided Add Person wizard.
 *
 * Variables injected by the route handler:
 *   $customFields  list<PersonCustomMaster> fields the user may see
 *   $fullEditorUrl string  the full editor, on the same family when one was given
 *   $wizardConfig  array   roles, classifications, grades, groups, the starting family, formats, CSRF token
 */

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\view\PageHeader;

$rootPath = SystemURLs::getRootPath();
$sPageHeaderButtons = PageHeader::buttons([
    ['label' => gettext('Use the full editor'), 'url' => $fullEditorUrl, 'icon' => 'fa-pen-to-square', 'class' => 'btn-outline-secondary', 'adminOnly' => false],
]);
require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$steps = [
    'person' => gettext('Person'),
    'family' => gettext('Family'),
    'classification' => gettext('Classification'),
];
if ($wizardConfig['groups'] !== []) {
    $steps['groups'] = gettext('Groups');
}
if ($customFields !== []) {
    $steps['custom'] = gettext('Custom Fields');
}
$steps['review'] = gettext('Review');
?>

<div class="container-xl" id="person-wizard">
    <ul class="steps steps-counter steps-blue mb-4" id="person-wizard-steps">
        <?php foreach (array_keys($steps) as $index => $stepKey): ?>
        <li class="step-item<?= $index === 0 ? ' active' : '' ?>" data-step-nav="<?= $stepKey ?>">
            <a href="#" class="text-reset" data-step-link="<?= $stepKey ?>"><?= $steps[$stepKey] ?></a>
        </li>
        <?php endforeach; ?>
    </ul>

    <div class="alert alert-danger d-none" id="person-wizard-errors" role="alert"></div>

    <form id="person-wizard-form" novalidate>
        <!-- Step: Person -->
        <section class="card mb-3" data-step="person">
            <div class="card-header"><h3 class="card-title"><i class="fa-solid fa-user me-2"></i><?= gettext('Person') ?></h3></div>
            <div class="card-body">
                <div class="row">
                    <div class="col-12 col-md-4 mb-3">
                        <label class="form-label required" for="wizard-person-firstName"><?= gettext('First Name') ?></label>
                        <input type="text" class="form-control" id="wizard-person-firstName" data-field="firstName" maxlength="50" required autofocus>
                    </div>
                    <div class="col-12 col-md-4 mb-3">
                        <label class="form-label" for="wizard-person-middleName"><?= gettext('Middle Name') ?></label>
                        <input type="text" class="form-control" id="wizard-person-middleName" data-field="middleName" maxlength="50">
                    </div>
                    <div class="col-8 col-md-3 mb-3">
                        <label class="form-label required" for="wizard-person-lastName"><?= gettext('Last Name') ?></label>
                        <input type="text" class="form-control" id="wizard-person-lastName" data-field="lastName" maxlength="50">
                        <div class="form-text d-none" id="wizard-person-lastName-hint"><?= gettext('Leave blank to use the family name.') ?></div>
                    </div>
                    <div class="col-4 col-md-1 mb-3">
                        <label class="form-label" for="wizard-person-suffix"><?= gettext('Suffix') ?></label>
                        <input type="text" class="form-control" id="wizard-person-suffix" data-field="suffix" maxlength="50">
                    </div>
                    <div class="col-12 col-sm-6 col-md-4 mb-3">
                        <label class="form-label" for="wizard-person-gender"><?= gettext('Gender') ?></label>
                        <select class="form-select" id="wizard-person-gender" data-field="gender">
                            <option value="0"><?= gettext('Select Gender') ?></option>
                            <option value="1"><?= gettext('Male') ?></option>
                            <option value="2"><?= gettext('Female') ?></option>
                        </select>
                    </div>
                    <div class="col-12 col-sm-6 col-md-4 mb-3">
                        <label class="form-label" for="wizard-person-birthDate"><?= gettext('Birth Date') ?></label>
                        <input type="date" class="form-control" id="wizard-person-birthDate" data-field="birthDate">
                        <label class="form-check mt-1 mb-0">
                            <input type="checkbox" class="form-check-input" id="wizard-person-hideAge" data-field="hideAge">
                            <span class="form-check-label small"><?= gettext('Hide Age') ?></span>
                        </label>
                    </div>
                    <div class="col-12 col-md-4 mb-3">
                        <label class="form-label" for="wizard-person-email"><?= gettext('Email') ?></label>
                        <input type="email" class="form-control" id="wizard-person-email" data-field="email" maxlength="100">
                    </div>
                    <div class="col-12 col-sm-6 col-md-4 mb-3">
                        <label class="form-label" for="wizard-person-cellPhone"><?= gettext('Mobile Phone') ?></label>
                        <input type="tel" class="form-control" id="wizard-person-cellPhone" data-field="cellPhone" maxlength="30">
                    </div>
                    <div class="col-12 col-sm-6 col-md-4 mb-3">
                        <label class="form-label" for="wizard-person-homePhone"><?= gettext('Home Phone') ?></label>
                        <input type="tel" class="form-control" id="wizard-person-homePhone" data-field="homePhone" maxlength="30">
                    </div>
                </div>
            </div>
        </section>

        <!-- Step: Family -->
        <section class="card mb-3 d-none" data-step="family">
            <div class="card-header"><h3 class="card-title"><i class="fa-solid fa-people-roof me-2"></i><?= gettext('Family') ?></h3></div>
            <div class="card-body">
                <p class="text-secondary"><?= gettext('Add this person to an existing family, or skip this step.') ?></p>
                <div class="row">
                    <div class="col-12 col-md-8 mb-3">
                        <label class="form-label" for="wizard-person-familyId"><?= gettext('Family') ?></label>
                        <select class="form-select" id="wizard-person-familyId" data-field="familyId" data-placeholder="<?= InputUtils::escapeAttribute(gettext('Search by family name')) ?>"></select>
                    </div>
                    <div class="col-12 col-md-4 mb-3">
                        <label class="form-label" for="wizard-person-roleId"><?= gettext('Family Role') ?></label>
                        <select class="form-select" id="wizard-person-roleId" data-field="roleId" disabled></select>
                    </div>
                </div>
                <div class="form-text">
                    <?= gettext('A new household with several members is quicker with Add New Family.') ?>
                    <a href="<?= $rootPath ?>/people/family/wizard"><?= gettext('Add New Family') ?></a>
                </div>
            </div>
        </section>

        <!-- Step: Classification -->
        <section class="card mb-3 d-none" data-step="classification">
            <div class="card-header"><h3 class="card-title"><i class="fa-solid fa-id-badge me-2"></i><?= gettext('Classification') ?></h3></div>
            <div class="card-body">
                <div class="row">
                    <div class="col-12 col-md-6 mb-3">
                        <label class="form-label" for="wizard-person-classificationId"><?= gettext('Classification') ?></label>
                        <select class="form-select" id="wizard-person-classificationId" data-field="classificationId"></select>
                    </div>
                    <div class="col-12 col-md-6 mb-3" id="wizard-grade-col">
                        <label class="form-label" for="wizard-person-gradeId"><?= gettext('Grade') ?></label>
                        <select class="form-select" id="wizard-person-gradeId" data-field="gradeId"></select>
                    </div>
                </div>
            </div>
        </section>

        <?php if ($wizardConfig['groups'] !== []): ?>
        <!-- Step: Groups -->
        <section class="card mb-3 d-none" data-step="groups">
            <div class="card-header"><h3 class="card-title"><i class="fa-solid fa-user-group me-2"></i><?= gettext('Groups') ?></h3></div>
            <div class="card-body">
                <p class="text-secondary"><?= gettext('Add this person to groups now, or skip this step.') ?></p>
                <div class="row g-2 align-items-end">
                    <div class="col-12 col-md-5">
                        <select class="form-select" id="wizard-group-select" aria-label="<?= InputUtils::escapeAttribute(gettext('Group')) ?>"></select>
                    </div>
                    <div class="col-8 col-md-4">
                        <select class="form-select" id="wizard-group-role" aria-label="<?= InputUtils::escapeAttribute(gettext('Role')) ?>"></select>
                    </div>
                    <div class="col-4 col-md-3">
                        <button type="button" class="btn btn-outline-primary w-100" id="wizard-group-add"><i class="fa-solid fa-plus me-1"></i><?= gettext('Add') ?></button>
                    </div>
                </div>
                <div class="d-flex flex-wrap gap-2 mt-3" id="wizard-group-list"></div>
            </div>
        </section>
        <?php endif; ?>

        <?php if ($customFields !== []): ?>
        <!-- Step: Custom Fields -->
        <section class="card mb-3 d-none" data-step="custom" id="wizard-custom-fields">
            <div class="card-header"><h3 class="card-title"><i class="fa-solid fa-list-check me-2"></i><?= gettext('Custom Fields') ?></h3></div>
            <div class="card-body">
                <?php include __DIR__ . '/partials/wizard-custom-fields.php'; ?>
            </div>
        </section>
        <?php endif; ?>

        <!-- Step: Review -->
        <section class="card mb-3 d-none" data-step="review">
            <div class="card-header"><h3 class="card-title"><i class="fa-solid fa-check me-2"></i><?= gettext('Review') ?></h3></div>
            <div class="card-body" id="wizard-review"></div>
            <div class="card-footer text-secondary small">
                <?= gettext('After the person is created you land on their page, where you can add a photo, an address, notes and properties.') ?>
            </div>
        </section>

        <div class="d-flex flex-wrap gap-2 mb-4">
            <button type="button" class="btn btn-outline-secondary" id="wizard-back" disabled>
                <i class="fa-solid fa-chevron-left me-1"></i><?= gettext('Back') ?>
            </button>
            <a class="btn btn-link link-secondary" href="<?= $rootPath ?>/people/list"><?= gettext('Cancel') ?></a>
            <button type="button" class="btn btn-primary ms-auto" id="wizard-next">
                <?= gettext('Next') ?><i class="fa-solid fa-chevron-right ms-1"></i>
            </button>
            <button type="button" class="btn btn-success ms-auto d-none" id="wizard-create">
                <i class="fa-solid fa-check me-1"></i><?= gettext('Create Person') ?>
            </button>
        </div>
    </form>
</div>

<script nonce="<?= SystemURLs::getCSPNonce() ?>">window.CRM.personWizard = <?= InputUtils::jsonEncodeForScript($wizardConfig) ?>;</script>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/people-person-wizard.min.js') ?>" nonce="<?= SystemURLs::getCSPNonce() ?>"></script>
<?php
require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
