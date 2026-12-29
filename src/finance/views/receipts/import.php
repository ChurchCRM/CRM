<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\CanadianDonationReceiptService;
use ChurchCRM\Service\GivingStatementService;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;

/**
 * @var array<int, array{id: int, label: string, inactive: bool}> $families
 * @var int $familyId
 * @var int $year
 * @var \ChurchCRM\model\ChurchCRM\Pledge[] $payments the family's payments in the year, once both are chosen
 * @var array $input the answers sent, when the form comes back with an error
 */

require SystemURLs::getDocumentRoot() . '/Include/Header.php';
$base = SystemURLs::getRootPath() . '/finance/receipts/import';
$thisYear = (int) DateTimeUtils::getToday()->format('Y');
require __DIR__ . '/_flash.php';
$answer = static fn (string $key): string => is_scalar($input[$key] ?? null) ? (string) $input[$key] : '';
$chosen = array_map(intval(...), array_filter((array) ($input['payments'] ?? []), is_scalar(...)));
?>

<div class="card mb-3">
    <div class="card-body">
        <form method="get" action="<?= InputUtils::escapeAttribute($base) ?>" class="row g-2 align-items-end" id="importChoose">
            <div class="col-12 col-md-6">
                <label class="form-label" for="importFamily"><?= gettext('Family') ?></label>
                <select class="form-select" id="importFamily" name="familyId" required>
                    <option value=""><?= gettext('Select') ?></option>
                    <?php foreach ($families as $option) : ?>
                    <option value="<?= (int) $option['id'] ?>" <?= (int) $option['id'] === $familyId ? 'selected' : '' ?>><?= InputUtils::escapeHTML($option['inactive'] ? sprintf(gettext('%s (Inactive)'), $option['label']) : $option['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label" for="importYearChoose"><?= gettext('Gift Calendar Year') ?></label>
                <input class="form-control" type="number" id="importYearChoose" name="year" min="1991" max="<?= $thisYear ?>" value="<?= $year > 0 ? $year : $thisYear - 1 ?>" required>
            </div>
            <div class="col-6 col-md-3"><button class="btn btn-outline-primary w-100" type="submit"><?= gettext('Show gifts') ?></button></div>
        </form>
    </div>
</div>

<?php if ($familyId > 0 && $year > 0) : ?>
<form method="post" action="<?= InputUtils::escapeAttribute($base) ?>" enctype="multipart/form-data" id="importForm">
    <?= CSRFUtils::getTokenInputField('canadian_receipts') ?>
    <input type="hidden" name="idempotencyKey" value="<?= InputUtils::escapeAttribute($idempotencyKey) ?>">
    <input type="hidden" name="familyId" value="<?= $familyId ?>">
    <input type="hidden" name="year" value="<?= $year ?>">
    <div class="card mb-3"><div class="card-body">
        <div class="row g-3">
            <div class="col-12 col-md-6">
                <label class="form-label" for="importSerial"><?= gettext('Receipt No.') ?></label>
                <input class="form-control" id="importSerial" name="serial" value="<?= InputUtils::escapeAttribute($answer('serial')) ?>" maxlength="40" required>
            </div>
            <div class="col-12 col-md-6">
                <label class="form-label" for="importIssueDate"><?= gettext('Issue Date') ?></label>
                <input class="form-control" type="date" id="importIssueDate" name="issueDate" value="<?= InputUtils::escapeAttribute($answer('issueDate')) ?>" min="<?= $year ?>-01-01" max="<?= DateTimeUtils::getTodayDate() ?>" required>
            </div>
            <div class="col-12">
                <label class="form-label" for="importDonor"><?= gettext('Donor Name as Printed') ?></label>
                <input class="form-control" id="importDonor" name="donorName" value="<?= InputUtils::escapeAttribute($answer('donorName')) ?>" maxlength="300" required>
            </div>
            <div class="col-12 col-md-6">
                <label class="form-label" for="importKind"><?= gettext('Kind') ?></label>
                <select class="form-select" id="importKind" name="kind" required>
                    <option value="annual" <?= $answer('kind') === 'annual' ? 'selected' : '' ?>><?= gettext('Annual') ?></option>
                    <option value="individual" <?= $answer('kind') === 'individual' ? 'selected' : '' ?>><?= gettext('Individual gifts') ?></option>
                </select>
            </div>
            <div class="col-12 col-md-6">
                <label class="form-label" for="importState"><?= gettext('State') ?></label>
                <select class="form-select" id="importState" name="state" required>
                    <option value="active" <?= $answer('state') === 'active' ? 'selected' : '' ?>><?= gettext('Issued and still valid') ?></option>
                    <option value="cancelled" <?= $answer('state') === 'cancelled' ? 'selected' : '' ?>><?= gettext('Cancelled') ?></option>
                </select>
            </div>
            <div class="col-12">
                <label class="form-label" for="importCancelReason"><?= gettext('Cancellation Reason (cancelled receipts only)') ?></label>
                <input class="form-control" id="importCancelReason" name="cancelReason" value="<?= InputUtils::escapeAttribute($answer('cancelReason')) ?>" maxlength="400">
            </div>
            <div class="col-12">
                <label class="form-label" for="importEvidence"><?= gettext('Evidence') ?></label>
                <textarea class="form-control" id="importEvidence" name="evidence" maxlength="1000" rows="2" required><?= InputUtils::escapeHTML($answer('evidence')) ?></textarea>
                <div class="form-text"><?= gettext('Who issued the receipt, and where the original record is kept.') ?></div>
            </div>
            <div class="col-12">
                <label class="form-label" for="importOriginal"><?= gettext('Receipt PDF (optional)') ?></label>
                <input class="form-control" type="file" id="importOriginal" name="original" accept="application/pdf,.pdf">
                <div class="form-text"><?= gettext('Attach only the PDF the donor actually received. Without it, the register records that no original is kept; it never makes one.') ?></div>
            </div>
        </div>
    </div></div>
    <div class="card mb-3">
        <div class="card-header"><h3 class="card-title"><?= gettext('Gifts the Receipt Covered') ?></h3></div>
        <div class="table-responsive">
            <table class="table table-vcenter card-table" id="importPayments">
                <thead><tr><th></th><th><?= gettext('Date') ?></th><th><?= gettext('Fund') ?></th><th class="text-end"><?= gettext('Amount') ?></th></tr></thead>
                <tbody>
                    <?php if ($payments === []) : ?><tr><td colspan="4" class="text-secondary"><?= gettext('No payments for this family in this year.') ?></td></tr><?php endif; ?>
                    <?php foreach ($payments as $payment) : ?>
                    <tr>
                        <td><input class="form-check-input" type="checkbox" name="payments[]" value="<?= (int) $payment->getId() ?>" <?= in_array((int) $payment->getId(), $chosen, true) ? 'checked' : '' ?> aria-label="<?= InputUtils::escapeAttribute(gettext('Covered by this receipt')) ?>"></td>
                        <td><?= InputUtils::escapeHTML(DateTimeUtils::formatDate($payment->getDate('Y-m-d'))) ?></td>
                        <td><?= InputUtils::escapeHTML($payment->getDonationFund()?->getName() ?? gettext('Undesignated')) ?></td>
                        <td class="text-end"><?= InputUtils::escapeHTML(CanadianDonationReceiptService::formatCents(GivingStatementService::cents($payment->getAmount()))) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="card-footer">
            <label class="form-check mb-0"><input class="form-check-input" type="checkbox" name="giftsOutsideLedger" value="1" id="importOutsideLedger" <?= $answer('giftsOutsideLedger') === '1' ? 'checked' : '' ?>><span class="form-check-label"><?= gettext('This receipt covered gifts that are not recorded in ChurchCRM.') ?></span></label>
        </div>
    </div>
    <button class="btn btn-primary" type="submit" id="importSubmit"><?= gettext('Add to Register') ?></button>
</form>
<?php endif; ?>

<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
