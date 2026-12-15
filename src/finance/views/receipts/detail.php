<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\CanadianDonationReceipt;
use ChurchCRM\Service\CanadianDonationReceiptService;
use ChurchCRM\Service\GivingStatementService;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;

/**
 * @var CanadianDonationReceipt $receipt
 * @var array $snapshot what the receipt prints, frozen at preparation
 * @var CanadianDonationReceipt[] $chain oldest first
 * @var ?CanadianDonationReceipt $replacement the replacement that was issued for this receipt
 * @var \ChurchCRM\model\ChurchCRM\CanadianDonationReceiptEvent[] $events
 * @var string[] $flags review warnings
 * @var ?\ChurchCRM\model\ChurchCRM\Family $family
 * @var bool $originalIntact
 * @var ?\ChurchCRM\model\ChurchCRM\Pledge[] $unmatched payments that may be this imported receipt's gifts, while they are unmatched
 */

require SystemURLs::getDocumentRoot() . '/Include/Header.php';
$badge = require __DIR__ . '/_state.php';
$base = SystemURLs::getRootPath() . '/finance/receipts';
$state = $receipt->getState();
require __DIR__ . '/_flash.php';
?>

<?php if ($state === CanadianDonationReceipt::STATE_CANCELLED) : ?>
<div class="alert alert-danger" role="alert" id="receiptCancelled">
    <strong class="fs-3"><?= CanadianDonationReceipt::LABEL_CANCELLED ?></strong>
    <?php if ($replacement !== null) : ?><div><?= InputUtils::escapeHTML(sprintf(gettext('Replaced by receipt No. %s.'), $replacement->getSerial())) ?></div><?php endif; ?>
    <div><?= InputUtils::escapeHTML(sprintf(gettext('Cancelled on %1$s: %2$s'), DateTimeUtils::formatDate($receipt->getCancelledAt('Y-m-d')), (string) $receipt->getCancelReason())) ?></div>
    <div><?= gettext('This receipt is not valid. Its number is never reused, and its original stays in the archive for the records.') ?></div>
</div>
<?php elseif ($state === CanadianDonationReceipt::STATE_PREPARED) : ?>
<div class="alert alert-warning" role="status" id="receiptPrepared"><?= gettext('This receipt was prepared but never issued, for example because the server stopped part way. It is not available to anyone until it is finished or cancelled.') ?></div>
<?php endif; ?>
<?php foreach ($flags as $flag) : ?>
<div class="alert alert-warning" role="status" data-review-flag><?= InputUtils::escapeHTML($flag) ?> <?= gettext('The receipt itself does not change. If it is now wrong, replace it.') ?></div>
<?php endforeach; ?>

<div class="row g-3">
    <div class="col-12 col-lg-7">
        <div class="card mb-3">
            <div class="card-header d-flex flex-wrap gap-2 align-items-center">
                <h3 class="card-title me-auto"><?= InputUtils::escapeHTML(sprintf(gettext('Receipt No. %s'), $receipt->getSerial())) ?> <?= $badge($receipt) ?></h3>
                <?php if ($state === CanadianDonationReceipt::STATE_ISSUED && $receipt->hasRetainedOriginal()) : ?>
                <a class="btn btn-primary" id="downloadCopy" target="_blank" rel="noopener" href="<?= InputUtils::escapeAttribute($base . '/' . $receipt->getId() . '/copy') ?>" title="<?= InputUtils::escapeAttribute(gettext('For the donor: every page is marked as a copy, not a second receipt.')) ?>"><i class="fa-solid fa-copy me-1"></i><?= gettext('Download Copy') ?></a>
                <?php endif; ?>
                <?php if ($state !== CanadianDonationReceipt::STATE_PREPARED && $receipt->hasRetainedOriginal()) : ?>
                <a class="btn <?= $state === CanadianDonationReceipt::STATE_ISSUED ? 'btn-outline-secondary' : 'btn-primary' ?>" id="downloadOriginal" target="_blank" rel="noopener" href="<?= InputUtils::escapeAttribute($base . '/' . $receipt->getId() . '/original') ?>"><i class="fa-solid fa-file-pdf me-1"></i><?= gettext('Download Original') ?></a>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <?php if ($state !== CanadianDonationReceipt::STATE_PREPARED && !$receipt->hasRetainedOriginal()) : ?>
                <div class="alert alert-secondary" role="status" id="noOriginal"><?= gettext('No original PDF was kept for this receipt. It cannot be downloaded as an original. To give the donor a receipt, replace it.') ?></div>
                <?php elseif ($receipt->hasRetainedOriginal() && !$originalIntact) : ?>
                <div class="alert alert-danger" role="alert" id="originalDamaged"><?= gettext('The retained original is missing or does not match its recorded fingerprint. Restore the receipt archive from backup; the receipt is never rebuilt from current data.') ?></div>
                <?php endif; ?>
                <dl class="row mb-0">
                    <dt class="col-sm-4"><?= gettext('Donor') ?></dt><dd class="col-sm-8"><?= InputUtils::escapeHTML($receipt->getDonorName()) ?><?php if (($snapshot['donor']['address'] ?? '') !== '') : ?><br><span class="text-secondary"><?= nl2br(InputUtils::escapeHTML($snapshot['donor']['address'])) ?></span><?php endif; ?></dd>
                    <dt class="col-sm-4"><?= gettext('Family') ?></dt><dd class="col-sm-8"><?php if ($family !== null) : ?><a href="<?= InputUtils::escapeAttribute(SystemURLs::getRootPath() . '/people/family/' . $family->getId()) ?>"><?= InputUtils::escapeHTML($family->getName()) ?></a><?php else : ?><span class="text-secondary"><?= gettext('Deleted') ?></span><?php endif; ?></dd>
                    <dt class="col-sm-4"><?= gettext('Gift Calendar Year') ?></dt><dd class="col-sm-8"><?= (int) $receipt->getYear() ?></dd>
                    <dt class="col-sm-4"><?= gettext('Issue Date') ?></dt><dd class="col-sm-8"><?= InputUtils::escapeHTML(DateTimeUtils::formatDate($receipt->getIssueDate('Y-m-d'))) ?></dd>
                    <dt class="col-sm-4"><?= gettext('Amount of gifts') ?></dt><dd class="col-sm-8"><?= InputUtils::escapeHTML(CanadianDonationReceiptService::amount($receipt, (int) $receipt->getGrossCents())) ?></dd>
                    <dt class="col-sm-4"><?= gettext('Amount of advantages') ?></dt><dd class="col-sm-8"><?= InputUtils::escapeHTML(CanadianDonationReceiptService::amount($receipt, (int) $receipt->getAdvantageCents())) ?></dd>
                    <dt class="col-sm-4"><?= gettext('Eligible Amount') ?></dt><dd class="col-sm-8"><?= InputUtils::escapeHTML(CanadianDonationReceiptService::amount($receipt, (int) $receipt->getEligibleCents())) ?></dd>
                    <dt class="col-sm-4"><?= gettext('Kind') ?></dt><dd class="col-sm-8"><?= $receipt->getKind() === CanadianDonationReceipt::KIND_ANNUAL ? gettext('Annual') : gettext('Individual gifts') ?><?= $receipt->getOrigin() === CanadianDonationReceipt::ORIGIN_IMPORTED ? ' — ' . gettext('Imported') : '' ?></dd>
                    <?php if ($receipt->getSigner() !== '') : ?><dt class="col-sm-4"><?= gettext('Signer') ?></dt><dd class="col-sm-8"><?= InputUtils::escapeHTML($receipt->getSigner()) ?></dd><?php endif; ?>
                    <?php if ($receipt->getEvidence() !== null) : ?><dt class="col-sm-4"><?= gettext('Evidence') ?></dt><dd class="col-sm-8"><?= InputUtils::escapeHTML($receipt->getEvidence()) ?></dd><?php endif; ?>
                    <?php if ($receipt->getReplaceReason() !== null) : ?><dt class="col-sm-4"><?= gettext('Replacement Reason') ?></dt><dd class="col-sm-8"><?= InputUtils::escapeHTML($receipt->getReplaceReason()) ?></dd><?php endif; ?>
                    <?php if ($receipt->getPdfSha256() !== null) : ?><dt class="col-sm-4"><?= gettext('PDF SHA-256') ?></dt><dd class="col-sm-8 text-break font-monospace small" id="originalSha"><?= InputUtils::escapeHTML($receipt->getPdfSha256()) ?></dd><?php endif; ?>
                </dl>
            </div>
        </div>

        <div class="card mb-3">
            <div class="card-header"><h3 class="card-title"><?= gettext('Gifts on This Receipt') ?></h3></div>
            <div class="table-responsive">
                <table class="table table-vcenter card-table" id="receiptSchedule">
                    <thead><tr><th><?= gettext('Date received') ?></th><th><?= gettext('Fund') ?></th><th class="text-end"><?= gettext('Amount') ?></th></tr></thead>
                    <tbody>
                        <?php foreach ($snapshot['schedule'] ?? [] as $row) : ?>
                        <tr><td><?= InputUtils::escapeHTML(DateTimeUtils::formatDate((string) $row['date'])) ?></td><td><?= InputUtils::escapeHTML((string) ($row['fund'] ?? '')) ?></td><td class="text-end"><?= InputUtils::escapeHTML(CanadianDonationReceiptService::amount($receipt, (int) $row['cents'])) ?></td></tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-12 col-lg-5">
        <?php if ($unmatched !== null) : ?>
        <div class="card mb-3 border-warning" id="matchCard">
            <div class="card-header"><h3 class="card-title"><?= gettext('Match Gifts') ?></h3></div>
            <form method="post" action="<?= InputUtils::escapeAttribute($base . '/' . $receipt->getId() . '/match') ?>" id="matchForm">
                <?= CSRFUtils::getTokenInputField('canadian_receipts') ?>
                <div class="card-body">
                    <p><?= gettext('This receipt covers gifts that were not in ChurchCRM when it was imported. No other receipt can be issued for this family and year until you match them.') ?></p>
                    <p class="text-secondary mb-0"><?= gettext('Choose the payments entered for these gifts, or confirm that none of this year\'s payments are on this receipt.') ?></p>
                </div>
                <div class="table-responsive">
                    <table class="table table-vcenter card-table" id="matchPayments">
                        <thead><tr><th></th><th><?= gettext('Date') ?></th><th><?= gettext('Fund') ?></th><th class="text-end"><?= gettext('Amount') ?></th></tr></thead>
                        <tbody>
                            <?php if ($unmatched === []) : ?><tr><td colspan="4" class="text-secondary"><?= gettext('No payments for this family in this year.') ?></td></tr><?php endif; ?>
                            <?php foreach ($unmatched as $payment) : ?>
                            <tr>
                                <td><input class="form-check-input" type="checkbox" name="payments[]" value="<?= (int) $payment->getId() ?>" aria-label="<?= InputUtils::escapeAttribute(gettext('Covered by this receipt')) ?>"></td>
                                <td><?= InputUtils::escapeHTML(DateTimeUtils::formatDate($payment->getDate('Y-m-d'))) ?></td>
                                <td><?= InputUtils::escapeHTML($payment->getDonationFund()?->getName() ?? gettext('Undesignated')) ?></td>
                                <td class="text-end"><?= InputUtils::escapeHTML(CanadianDonationReceiptService::formatCents(GivingStatementService::cents($payment->getAmount()))) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="card-footer">
                    <label class="form-check mb-3"><input class="form-check-input" type="checkbox" name="noneMatch" value="1" id="matchNone"><span class="form-check-label"><?= gettext('None of these payments are on this receipt.') ?></span></label>
                    <button class="btn btn-primary" type="submit"><?= gettext('Match Gifts') ?></button>
                </div>
            </form>
        </div>
        <?php endif; ?>
        <?php if ($state === CanadianDonationReceipt::STATE_ISSUED && $receipt->getKind() === CanadianDonationReceipt::KIND_ANNUAL && $family !== null) : ?>
        <div class="card mb-3">
            <div class="card-body">
                <p><?= gettext('Lost, incorrect, or missing gifts? A replacement gets a new number and today\'s date, names this receipt, and cancels it.') ?></p>
                <a class="btn btn-outline-primary" id="replaceReceipt" href="<?= InputUtils::escapeAttribute($base . '/' . $receipt->getId() . '/replace') ?>"><i class="fa-solid fa-arrows-rotate me-1"></i><?= gettext('Replace Receipt') ?></a>
            </div>
        </div>
        <?php endif; ?>
        <?php if ($state === CanadianDonationReceipt::STATE_PREPARED) : ?>
        <div class="card mb-3">
            <div class="card-body">
                <form method="post" action="<?= InputUtils::escapeAttribute($base . '/' . $receipt->getId() . '/finish') ?>" id="finishForm">
                    <?= CSRFUtils::getTokenInputField('canadian_receipts') ?>
                    <p><?= gettext('Finish issuing it from the details it was prepared with, or cancel it below.') ?></p>
                    <button class="btn btn-primary" type="submit"><?= gettext('Finish Issuing') ?></button>
                </form>
            </div>
        </div>
        <?php endif; ?>
        <?php if ($state !== CanadianDonationReceipt::STATE_CANCELLED) : ?>
        <div class="card mb-3">
            <div class="card-header"><h3 class="card-title"><?= gettext('Cancel Receipt') ?></h3></div>
            <div class="card-body">
                <form method="post" action="<?= InputUtils::escapeAttribute($base . '/' . $receipt->getId() . '/cancel') ?>" id="cancelForm">
                    <?= CSRFUtils::getTokenInputField('canadian_receipts') ?>
                    <input type="hidden" name="idempotencyKey" value="<?= InputUtils::escapeAttribute($idempotencyKey) ?>">
                    <label class="form-label" for="cancelReason"><?= gettext('Reason') ?></label>
                    <textarea class="form-control mb-2" id="cancelReason" name="reason" maxlength="400" rows="2" required></textarea>
                    <div class="form-text mb-2"><?= gettext('Use this for a spoiled or mistaken receipt. To give the donor a corrected receipt, use Replace instead.') ?></div>
                    <button class="btn btn-outline-danger" type="submit"><?= gettext('Cancel Receipt') ?></button>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <?php if (count($chain) > 1) : ?>
        <div class="card mb-3">
            <div class="card-header"><h3 class="card-title"><?= gettext('Replacement Chain') ?></h3></div>
            <ul class="list-group list-group-flush" id="replacementChain">
                <?php foreach ($chain as $link) : ?>
                <li class="list-group-item d-flex justify-content-between align-items-center">
                    <?php if ($link->getId() === $receipt->getId()) : ?><strong><?= InputUtils::escapeHTML($link->getSerial()) ?></strong><?php else : ?><a href="<?= InputUtils::escapeAttribute($base . '/' . $link->getId()) ?>"><?= InputUtils::escapeHTML($link->getSerial()) ?></a><?php endif; ?>
                    <?= $badge($link) ?>
                </li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php endif; ?>

        <div class="card mb-3">
            <div class="card-header"><h3 class="card-title"><?= gettext('History') ?></h3></div>
            <ul class="list-group list-group-flush" id="receiptEvents">
                <?php foreach ($events as $event) : ?>
                <li class="list-group-item"><span class="text-secondary small"><?= InputUtils::escapeHTML(DateTimeUtils::formatDate($event->getDate('Y-m-d'))) ?></span> <?= InputUtils::escapeHTML(CanadianDonationReceiptService::eventText($event)) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    </div>
</div>

<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
