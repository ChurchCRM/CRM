<?php

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\InputUtils;

/**
 * Church register entries on a person (baptism, marriage, funeral...), with add, edit and remove.
 *
 * @var int $registerPersonId
 */
?>
<?php $canEditRegister = AuthenticationManager::getCurrentUser()->canRecordRegisterEntries(); ?>
<div class="card mb-3" id="register-card"
     data-can-edit="<?= $canEditRegister ? '1' : '0' ?>"
     data-person-id="<?= (int) $registerPersonId ?>"
     data-csrf-token="<?= InputUtils::escapeAttribute(CSRFUtils::generateToken()) ?>"
     data-register-url="<?= SystemURLs::getRootPath() ?>/people/register">
    <div class="card-header d-flex align-items-center">
        <h3 class="card-title m-0"><i class="fa-solid fa-book-bible me-1"></i><?= gettext('Church Register') ?></h3>
        <?php if ($canEditRegister) { ?>
        <div class="ms-auto">
            <button type="button" class="btn btn-sm btn-ghost-primary d-print-none" id="register-add">
                <i class="fa-solid fa-plus me-1"></i><?= gettext('Add Entry') ?>
            </button>
        </div>
        <?php } ?>
    </div>
    <div class="card-body">
        <div id="register-notices" aria-live="polite"></div>
        <div id="register-list" aria-live="polite">
            <div class="text-body-secondary small"><?= gettext('Loading...') ?></div>
        </div>
    </div>
</div>

<div class="modal fade" id="register-entry-modal" tabindex="-1" aria-labelledby="register-entry-title" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <form class="modal-content" id="register-entry-form" novalidate>
            <div class="modal-header">
                <h5 class="modal-title" id="register-entry-title"><?= gettext('Register Entry') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= gettext('Close') ?>"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="entryId" value="">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label required" for="register-entry-type"><?= gettext('Register') ?></label>
                        <select class="form-select" id="register-entry-type" name="typeId" required></select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label required" for="register-entry-date"><?= gettext('Date') ?></label>
                        <input type="date" class="form-control" id="register-entry-date" name="date" required>
                    </div>
                    <div class="col-md-6 d-none" id="register-entry-partner-row">
                        <label class="form-label required" for="register-entry-partner"><?= gettext('Partner') ?></label>
                        <select class="form-select" id="register-entry-partner" name="partnerId" data-placeholder="<?= InputUtils::escapeAttribute(gettext('Search by name')) ?>"></select>
                        <input type="text" class="form-control mt-2" id="register-entry-partner-name" name="partnerName" maxlength="150" placeholder="<?= InputUtils::escapeAttribute(gettext('Or type a name not in ChurchCRM')) ?>" aria-label="<?= InputUtils::escapeAttribute(gettext('Partner name')) ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="register-entry-officiant"><?= gettext('Officiant') ?></label>
                        <select class="form-select" id="register-entry-officiant" name="officiantId" data-placeholder="<?= InputUtils::escapeAttribute(gettext('Search by name')) ?>"></select>
                        <input type="text" class="form-control mt-2" id="register-entry-officiant-name" name="officiantName" maxlength="150" placeholder="<?= InputUtils::escapeAttribute(gettext('Or type a name not in ChurchCRM')) ?>" aria-label="<?= InputUtils::escapeAttribute(gettext('Officiant name')) ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="register-entry-witnesses"><?= gettext('Witnesses or sponsors') ?></label>
                        <input type="text" class="form-control" id="register-entry-witnesses" name="witnesses" maxlength="500">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="register-entry-place"><?= gettext('Place') ?></label>
                        <input type="text" class="form-control" id="register-entry-place" name="place" maxlength="255">
                    </div>
                    <div class="col-12">
                        <div class="row g-2">
                            <div class="col-4">
                                <label class="form-label" for="register-entry-volume"><?= gettext('Volume') ?></label>
                                <input type="text" class="form-control" id="register-entry-volume" name="volume" maxlength="20">
                            </div>
                            <div class="col-4">
                                <label class="form-label" for="register-entry-page"><?= gettext('Page') ?></label>
                                <input type="text" class="form-control" id="register-entry-page" name="page" maxlength="20">
                            </div>
                            <div class="col-4">
                                <label class="form-label" for="register-entry-number"><?= gettext('Entry number') ?></label>
                                <input type="text" class="form-control" id="register-entry-number" name="entryNumber" maxlength="20">
                            </div>
                        </div>
                        <div class="form-text"><?= gettext('Where the entry is in the paper register, if your church keeps one.') ?></div>
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="register-entry-remarks"><?= gettext('Remarks') ?></label>
                        <textarea class="form-control" id="register-entry-remarks" name="remarks" rows="2" maxlength="1000"></textarea>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-link link-secondary" data-bs-dismiss="modal"><?= gettext('Cancel') ?></button>
                <button type="submit" class="btn btn-primary ms-auto" id="register-entry-save"><i class="fa-solid fa-check me-1"></i><?= gettext('Save') ?></button>
            </div>
        </form>
    </div>
</div>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/people-register-card.min.js') ?>"></script>
