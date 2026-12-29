<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\InputUtils;

/**
 * Envelope Manager view.
 *
 * Variables injected by the envelopes.php route:
 *
 * @var string $sRootPath
 * @var array<int, string> $classifications option name keyed by classification id
 * @var int    $classificationId 0 for every family
 * @var string $sortBy 'name' or 'envelope'
 * @var string $assignStartNumber
 * @var array  $rows kind, id, label, envelope, original, invalid, duplicate — in display order
 * @var string $errorMessage
 * @var bool   $isUnsaved the envelope fields hold numbers that are not stored yet
 * @var bool   $showPeople person envelopes are enabled
 * @var string $show families, people, or everyone
 * @var bool   $includePeople this list includes people
 * @var string $saveLabel
 * @var string $unsavedMessage
 * @var string $confirmMessage
 * @var string $cardTitle
 * @var string $nameHeading
 * @var string $classificationLabel
 * @var string $emptyMessage
 * @var bool   $canEditPersonEnvelopes
 */

require SystemURLs::getDocumentRoot() . '/Include/Header.php';
?>

<div class="card mb-3">
    <div class="card-body">
        <form method="get" action="<?= $sRootPath ?>/finance/envelopes" id="envelope-filter" class="row g-2 align-items-end">
            <div class="col-md-5">
                <label class="form-label" for="classification"><?= InputUtils::escapeHTML($classificationLabel) ?></label>
                <select class="form-select" id="classification" name="classification">
                    <option value="0"><?= gettext('All') ?></option>
                    <?php foreach ($classifications as $optionId => $optionName): ?>
                    <option value="<?= $optionId ?>" <?= $classificationId === $optionId ? 'selected' : '' ?>><?= InputUtils::escapeHTML($optionName) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-5">
                <div class="form-label"><?= gettext('Sort by') ?></div>
                <div class="form-check form-check-inline">
                    <input class="form-check-input" type="radio" name="sortBy" value="name" id="sortByName" <?= $sortBy === 'name' ? 'checked' : '' ?>>
                    <label class="form-check-label" for="sortByName"><?= gettext('Last Name') ?></label>
                </div>
                <div class="form-check form-check-inline">
                    <input class="form-check-input" type="radio" name="sortBy" value="envelope" id="sortByEnvelope" <?= $sortBy === 'envelope' ? 'checked' : '' ?>>
                    <label class="form-check-label" for="sortByEnvelope"><?= gettext('Envelope Number') ?></label>
                </div>
            </div>
            <div class="col-md-2">
                <button type="submit" class="btn btn-outline-primary w-100"><i class="fa-solid fa-filter me-1"></i><?= gettext('Apply') ?></button>
            </div>
            <?php if ($showPeople): ?>
            <div class="col-12">
                <div class="form-label"><?= gettext('Show') ?></div>
                <div class="form-check form-check-inline">
                    <input class="form-check-input" type="radio" name="show" value="families" id="showFamilies" <?= $show === 'families' ? 'checked' : '' ?>>
                    <label class="form-check-label" for="showFamilies"><?= gettext('Families') ?></label>
                </div>
                <div class="form-check form-check-inline">
                    <input class="form-check-input" type="radio" name="show" value="people" id="showPeople" <?= $show === 'people' ? 'checked' : '' ?>>
                    <label class="form-check-label" for="showPeople"><?= gettext('People') ?></label>
                </div>
                <div class="form-check form-check-inline">
                    <input class="form-check-input" type="radio" name="show" value="everyone" id="showEveryone" <?= $show === 'everyone' ? 'checked' : '' ?>>
                    <label class="form-check-label" for="showEveryone"><?= gettext('Everyone') ?></label>
                </div>
            </div>
            <?php endif; ?>
        </form>
    </div>
</div>

<?php $lockPersonEnvelopeActions = $show === 'people' && !$canEditPersonEnvelopes; ?>
<?php if ($includePeople && !$canEditPersonEnvelopes): ?>
<div class="alert alert-info" role="status" id="envelope-person-permission">
    <i class="fa-solid fa-circle-info me-1"></i><?= InputUtils::escapeHTML(gettext('You need Edit Records permission to change a person\'s envelope number.')) ?>
</div>
<?php endif; ?>
<?php if ($errorMessage !== ''): ?>
<div class="alert alert-danger" role="alert" id="envelope-error">
    <i class="fa-solid fa-triangle-exclamation me-1"></i><?= InputUtils::escapeHTML($errorMessage) ?>
</div>
<?php elseif ($isUnsaved): ?>
<div class="alert alert-info" role="status" id="envelope-unsaved">
    <i class="fa-solid fa-circle-info me-1"></i><?= InputUtils::escapeHTML($unsavedMessage) ?>
</div>
<?php endif; ?>

<form method="post" action="<?= $sRootPath ?>/finance/envelopes" id="envelope-form">
    <?= CSRFUtils::getTokenInputField('envelope_manager') ?>
    <input type="hidden" name="envelopeForm" value="1">
    <input type="hidden" name="envelopeRowCount" value="<?= count(array_filter($rows, static fn (array $row): bool => $row['kind'] !== 'person' || $canEditPersonEnvelopes)) ?>">
    <input type="hidden" name="envelopePayload" id="envelope-payload" value="">
    <input type="hidden" name="classification" value="<?= $classificationId ?>">
    <input type="hidden" name="sortBy" value="<?= InputUtils::escapeAttribute($sortBy) ?>">
    <?php if ($showPeople): ?>
    <input type="hidden" name="show" value="<?= InputUtils::escapeAttribute($show) ?>">
    <?php endif; ?>
    <?php // Pressing Enter in a field must neither save nor renumber; a disabled first submit button blocks implicit submission. ?>
    <button type="submit" class="d-none" disabled aria-hidden="true" tabindex="-1"></button>

    <div class="card">
        <div class="card-header flex-wrap gap-2">
            <h3 class="card-title">
                <i class="fa-solid fa-envelope me-2"></i><?= InputUtils::escapeHTML($cardTitle) ?>
                <span class="badge bg-secondary-lt text-secondary ms-1"><?= count($rows) ?></span>
            </h3>
            <div class="card-actions btn-list">
                <button type="submit" class="btn btn-outline-secondary" name="action" value="zero" id="envelope-zero" <?= $lockPersonEnvelopeActions ? 'disabled' : '' ?>><?= gettext('Zero') ?></button>
                <div class="input-group w-auto">
                    <button type="submit" class="btn btn-outline-secondary" name="action" value="assign" id="envelope-assign" <?= $lockPersonEnvelopeActions ? 'disabled' : '' ?>><?= gettext('Assign starting at #') ?></button>
                    <input type="text" class="form-control" name="assignStartNumber" id="assignStartNumber" value="<?= InputUtils::escapeAttribute($assignStartNumber) ?>"
                           inputmode="numeric" maxlength="7" size="7" <?= $lockPersonEnvelopeActions ? 'disabled' : '' ?> aria-label="<?= InputUtils::escapeAttribute(gettext('Starting envelope number')) ?>">
                </div>
                <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#updateEnvelopesModal" <?= $rows === [] || $lockPersonEnvelopeActions ? 'disabled' : '' ?>>
                    <i class="fa-solid fa-floppy-disk me-1"></i><?= InputUtils::escapeHTML($saveLabel) ?>
                </button>
            </div>
        </div>
        <?php if ($rows === []): ?>
        <div class="card-body">
            <div class="text-secondary"><?= InputUtils::escapeHTML($emptyMessage) ?></div>
        </div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-vcenter card-table" id="envelope-table">
                <thead>
                    <tr>
                        <th><?= InputUtils::escapeHTML($nameHeading) ?></th>
                        <th class="w-25"><?= gettext('Envelope') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row): ?>
                    <?php $fieldName = ($row['kind'] === 'person' ? 'personEnvelopes' : 'envelopes') . '[' . (int) $row['id'] . ']'; ?>
                    <?php $personFieldLocked = $row['kind'] === 'person' && !$canEditPersonEnvelopes; ?>
                    <tr>
                        <td><?= InputUtils::escapeHTML($row['label']) ?></td>
                        <td class="<?= $row['duplicate'] ? 'bg-danger-lt' : '' ?>" <?= $row['duplicate'] ? 'title="' . InputUtils::escapeAttribute(gettext('Duplicate envelope number')) . '"' : '' ?>>
                            <input type="text"
                                   class="form-control form-control-sm <?= $row['invalid'] ? 'is-invalid' : '' ?>"
                                   name="<?= InputUtils::escapeAttribute($fieldName) ?>"
                                   value="<?= InputUtils::escapeAttribute($row['envelope']) ?>"
                                   inputmode="numeric"
                                   maxlength="7"
                                   data-envelope-row
                                   data-kind="<?= InputUtils::escapeAttribute($row['kind']) ?>"
                                   data-id="<?= (int) $row['id'] ?>"
                                   data-original="<?= InputUtils::escapeAttribute($row['original']) ?>"
                                   <?= $personFieldLocked ? 'disabled data-envelope-locked' : '' ?>
                                   aria-label="<?= InputUtils::escapeAttribute($row['label']) ?>">
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>

    <div class="modal fade" id="updateEnvelopesModal" tabindex="-1" aria-labelledby="updateEnvelopesModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="updateEnvelopesModalLabel"><?= gettext('Update Envelopes') ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= InputUtils::escapeAttribute(gettext('Close')) ?>"></button>
                </div>
                <div class="modal-body">
                    <span class="text-danger"><?= InputUtils::escapeHTML($confirmMessage) ?></span>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= gettext('Cancel') ?></button>
                    <button type="submit" class="btn btn-primary" name="action" value="save" id="envelope-save"><?= gettext('Confirm') ?></button>
                </div>
            </div>
        </div>
    </div>
</form>

<script src="<?= SystemURLs::assetVersioned('/skin/v2/finance-envelope-manager.min.js') ?>" nonce="<?= SystemURLs::getCSPNonce() ?>"></script>
<?php
require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
