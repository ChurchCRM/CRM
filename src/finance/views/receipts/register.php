<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\CanadianDonationReceiptService;
use ChurchCRM\Service\SystemService;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;

/**
 * @var \ChurchCRM\model\ChurchCRM\CanadianDonationReceipt[] $receipts
 * @var array<int, string[]> $flags review warnings by receipt id
 * @var array<int, string> $serials every serial by receipt id
 * @var array<int, string> $replacedBy serial of the replacement, by replaced receipt id
 * @var iterable<\ChurchCRM\model\ChurchCRM\CanadianDonationReceiptYear> $years reconciled years
 */

require SystemURLs::getDocumentRoot() . '/Include/Header.php';
$badge = require __DIR__ . '/_state.php';
$base = SystemURLs::getRootPath() . '/finance/receipts';
$thisYear = (int) DateTimeUtils::getToday()->format('Y');
require __DIR__ . '/_flash.php';
?>

<?php if ($archiveProblem !== '') : ?>
<div class="alert alert-warning" role="status" id="archiveProblem"><?= InputUtils::escapeHTML($archiveProblem) ?></div>
<?php endif; ?>

<div class="card mb-3">
    <div class="card-body">
        <form method="get" action="<?= InputUtils::escapeAttribute($base) ?>" class="row g-2 align-items-end" id="registerFilter">
            <div class="col-6 col-md-3">
                <label class="form-label" for="registerYear"><?= gettext('Gift Calendar Year') ?></label>
                <input class="form-control" type="number" id="registerYear" name="year" min="1991" max="<?= $thisYear ?>" value="<?= $year > 0 ? $year : '' ?>">
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label" for="registerState"><?= gettext('State') ?></label>
                <select class="form-select" id="registerState" name="state">
                    <option value=""><?= gettext('All') ?></option>
                    <?php foreach (['issued' => gettext('Issued'), 'prepared' => gettext('Prepared, not issued'), 'cancelled' => gettext('Cancelled')] as $value => $label) : ?>
                    <option value="<?= $value ?>" <?= $state === $value ? 'selected' : '' ?>><?= InputUtils::escapeHTML($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12 col-md-6 d-flex flex-wrap gap-2 justify-content-md-end">
                <button class="btn btn-primary" type="submit"><?= gettext('Filter') ?></button>
                <a class="btn btn-outline-secondary" href="<?= InputUtils::escapeAttribute($base . '/export' . ($year > 0 ? '?year=' . $year : '')) ?>" id="registerExport"><i class="fa-solid fa-file-zipper me-1"></i><?= $year > 0 ? InputUtils::escapeHTML(sprintf(gettext('Export %d Register and Originals'), $year)) : gettext('Export Register and Originals') ?></a>
            </div>
        </form>
    </div>
</div>

<div class="card mb-3">
    <div class="table-responsive">
        <table class="table table-vcenter card-table" id="receiptRegister">
            <thead>
                <tr>
                    <th><?= gettext('Receipt No.') ?></th>
                    <th class="d-none d-md-table-cell"><?= gettext('Year') ?></th>
                    <th><?= gettext('Donor') ?></th>
                    <th class="d-none d-sm-table-cell"><?= gettext('Issue Date') ?></th>
                    <th><?= gettext('State') ?></th>
                    <th class="text-end"><?= gettext('Eligible Amount') ?></th>
                    <th class="d-none d-lg-table-cell"><?= gettext('Replacement Chain') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if ($receipts === []) : ?>
                <tr><td colspan="7" class="text-secondary"><?= gettext('No receipts in the register yet.') ?></td></tr>
                <?php endif; ?>
                <?php foreach ($receipts as $receipt) : ?>
                <tr data-serial="<?= InputUtils::escapeAttribute($receipt->getSerial()) ?>">
                    <td>
                        <a href="<?= InputUtils::escapeAttribute($base . '/' . $receipt->getId()) ?>"><?= InputUtils::escapeHTML($receipt->getSerial()) ?></a>
                        <?php if ($receipt->getOrigin() === 'imported') : ?><span class="badge bg-secondary-lt text-secondary"><?= gettext('Imported') ?></span><?php endif; ?>
                        <?php if (isset($flags[$receipt->getId()])) : ?><span class="badge bg-warning-lt text-warning" title="<?= InputUtils::escapeAttribute(implode(' ', $flags[$receipt->getId()])) ?>"><?= gettext('Review') ?></span><?php endif; ?>
                    </td>
                    <td class="d-none d-md-table-cell"><?= (int) $receipt->getYear() ?></td>
                    <td><?= InputUtils::escapeHTML($receipt->getDonorName()) ?></td>
                    <td class="d-none d-sm-table-cell"><?= InputUtils::escapeHTML(DateTimeUtils::formatDate($receipt->getIssueDate('Y-m-d'))) ?></td>
                    <td><?= $badge($receipt) ?></td>
                    <td class="text-end"><?= InputUtils::escapeHTML(CanadianDonationReceiptService::amount($receipt, (int) $receipt->getEligibleCents())) ?></td>
                    <td class="text-secondary small d-none d-lg-table-cell">
                        <?php if ($receipt->getReplacesId() !== null) : ?><?= InputUtils::escapeHTML(sprintf(gettext('Replaces %s'), $serials[$receipt->getReplacesId()] ?? '')) ?><br><?php endif; ?>
                        <?php if (isset($replacedBy[$receipt->getId()])) : ?><?= InputUtils::escapeHTML(sprintf(gettext('Replaced by %s'), $replacedBy[$receipt->getId()])) ?><?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="row g-3">
    <div class="col-12 col-lg-6">
        <div class="card" id="reconcileCard">
            <div class="card-header"><h3 class="card-title"><?= gettext('Reconcile a Year') ?></h3></div>
            <div class="card-body">
                <p><?= gettext('Before the register issues annual receipts for a year, import every receipt already made for that year outside the register.') ?> <?= gettext('Include paper receipts, receipts from another program and earlier ChurchCRM PDFs. Then confirm the year here once.') ?></p>
                <?php $reconciled = []; foreach ($years as $row) { $reconciled[] = (int) $row->getYear(); } ?>
                <?php if ($reconciled !== []) : ?>
                <p class="text-secondary" id="reconciledYears"><?= InputUtils::escapeHTML(sprintf(gettext('Reconciled: %s'), implode(', ', $reconciled))) ?></p>
                <?php endif; ?>
                <form method="post" action="<?= InputUtils::escapeAttribute($base . '/reconcile') ?>" id="reconcileForm">
                    <?= CSRFUtils::getTokenInputField('canadian_receipts') ?>
                    <label class="form-label" for="reconcileYear"><?= gettext('Gift Calendar Year') ?></label>
                    <input class="form-control mb-2" type="number" id="reconcileYear" name="year" min="1991" max="<?= $thisYear ?>" value="<?= $thisYear - 1 ?>" required>
                    <label class="form-label" for="reconcileNote"><?= gettext('Note (optional)') ?></label>
                    <input class="form-control mb-2" type="text" id="reconcileNote" name="note" maxlength="1000">
                    <label class="form-check mb-3"><input class="form-check-input" type="checkbox" name="acknowledge" value="1" required><span class="form-check-label"><?= gettext('Every receipt made for this year outside the register has been imported, or there are none.') ?></span></label>
                    <button class="btn btn-primary" type="submit"><?= gettext('Reconcile Year') ?></button>
                </form>
            </div>
        </div>
    </div>
    <div class="col-12 col-lg-6">
        <div class="card" id="restoreCard">
            <div class="card-header"><h3 class="card-title"><?= gettext('Restore Originals') ?></h3></div>
            <div class="card-body">
                <p><?= gettext('The register itself is in every database backup.') ?> <?= gettext('If retained originals are lost or damaged, upload a register export here. Each PDF is written back only when it matches the fingerprint the register recorded.') ?></p>
                <p class="text-secondary" id="restoreLimit"><?= InputUtils::escapeHTML(sprintf(gettext('This server accepts uploads up to %s. For a larger register, filter it by year and export and restore one gift year at a time.'), SystemService::getMaxUploadFileSize())) ?></p>
                <form method="post" action="<?= InputUtils::escapeAttribute($base . '/restore') ?>" enctype="multipart/form-data" id="restoreForm">
                    <?= CSRFUtils::getTokenInputField('canadian_receipts') ?>
                    <input class="form-control mb-3" type="file" name="archive" accept=".zip,application/zip" required aria-label="<?= InputUtils::escapeAttribute(gettext('Register export (.zip)')) ?>">
                    <button class="btn btn-outline-primary" type="submit"><?= gettext('Restore Originals') ?></button>
                </form>
            </div>
        </div>
    </div>
</div>

<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
