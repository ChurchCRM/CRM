<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Pledge;
use ChurchCRM\Service\FinancialService;
use ChurchCRM\Service\PledgeWriter;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\CurrencyFormatter;
use ChurchCRM\Utils\DateTimeUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

/**
 * Variables injected by pledges.php route handler:
 *
 * @var array $pledge  Result of FinancialService::getPledgesByGroupKey()
 *   {
 *     groupKey:        string,
 *     familyId:        int,
 *     familyName:      string,
 *     date:            string (Y-m-d),
 *     fyId:            int,
 *     method:          string,
 *     checkNo:         string|null,
 *     depositId:       int|null,
 *     pledgeOrPayment: string ('Pledge'|'Payment'),
 *     schedule:        string|null,
 *     problem:         bool (a fund row is flagged as a problem),
 *     total:           float,
 *     funds:           array of {fundId, fundName, amount, nonDeductible, comment}
 *   }
 * @var array $history FinanceHistoryPresenter::present() entries, oldest first
 */

$isPledge   = ($pledge['pledgeOrPayment'] === 'Pledge');
$cardClass  = $isPledge ? 'bg-warning' : 'bg-primary text-white';
$badgeClass = $isPledge ? 'bg-warning text-dark' : 'bg-primary';
$iconClass  = $isPledge ? 'fa-file-signature' : 'fa-hand-holding-dollar';

$fyLabel    = FinancialService::formatFiscalYear($pledge['fyId']);

$methodLabels = [
    'CHECK'      => gettext('Check Payment'),
    'CASH'       => gettext('Cash'),
    'CREDITCARD' => gettext('Credit Card'),
    'BANKDRAFT'  => gettext('Bank Draft'),
    'TRANSFER'   => gettext('Bank Transfer'),
    'NONCASH'    => gettext('Gift in kind'),
];
$methodLabel = $methodLabels[$pledge['method']] ?? InputUtils::escapeHTML($pledge['method']);
$isGiftInKind = $pledge['method'] === Pledge::METHOD_GIFT_IN_KIND;
if ($isGiftInKind) {
    $methodLabel = InputUtils::escapeHTML(sprintf(gettext('Gift in kind: %s'), trim((string) ($pledge['funds'][0]['comment'] ?? ''))));
}

?>

<div class="container-xl">

    <?php if (!$isPledge && $pledge['problem']): ?>
    <div class="alert alert-warning" role="alert" id="paymentProblemAlert">
        <div class="d-flex align-items-start">
            <div class="me-3">
                <i class="fa-solid fa-triangle-exclamation fa-2x"></i>
            </div>
            <div class="flex-grow-1">
                <h4 class="alert-heading mb-2"><?= gettext('Flagged as a problem.') ?></h4>
                <p class="mb-3"><?= gettext('This payment is left off every giving statement, the statement CSV and the Member Portal. Clear the flag once you have checked the payment.') ?></p>
                <button type="button" class="btn btn-warning" id="clearProblemBtn">
                    <i class="fa-solid fa-flag-checkered me-1"></i><?= gettext('Clear problem flag') ?>
                </button>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Header Card -->
    <div class="card mb-3">
        <div class="card-header <?= $cardClass ?>">
            <h3 class="card-title">
                <i class="fa-solid <?= $iconClass ?> me-2"></i>
                <?= $isPledge ? gettext('Pledge') : gettext('Payment') ?>
                <span class="badge <?= $badgeClass ?> ms-2">
                    <?= InputUtils::escapeHTML($pledge['pledgeOrPayment']) ?>
                </span>
            </h3>
            <div class="card-options">
                <a href="<?= InputUtils::escapeAttribute(FinancialService::viewUrl($pledge['groupKey'], $pledge['pledgeOrPayment'], true)) ?>"
                   class="btn btn-sm btn-light">
                    <i class="fa-solid fa-pencil me-1"></i><?= gettext('Edit') ?>
                </a>
            </div>
        </div>

        <div class="card-body">
            <div class="row g-3">
                <div class="col-sm-6 col-lg-3">
                    <div class="text-muted small mb-1"><?= gettext('Family') ?></div>
                    <div class="fw-bold">
                        <?php if (!empty($pledge['familyId'])): ?>
                        <a href="<?= $sRootPath ?>/people/family/<?= (int) $pledge['familyId'] ?>">
                            <?= InputUtils::escapeHTML($pledge['familyName']) ?>
                        </a>
                        <?php elseif (!empty($pledge['personId'])): ?>
                        <?= gettext('No family') ?>
                        <?php else: ?>
                        <?= gettext('Anonymous') ?>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if (!empty($pledge['personId'])): ?>
                <div class="col-sm-6 col-lg-3" id="pledge-given-by">
                    <div class="text-muted small mb-1"><?= gettext('Given by') ?></div>
                    <div class="fw-bold">
                        <a href="<?= $sRootPath ?>/people/view/<?= (int) $pledge['personId'] ?>"><?= InputUtils::escapeHTML((string) $pledge['personName']) ?></a>
                        <?php if (!empty($pledge['personDeceased'])): ?><span class="badge bg-secondary-lt text-secondary ms-1" data-cy="pledge-given-by-deceased"><?= gettext('Deceased') ?></span><?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>

                <div class="col-sm-6 col-lg-3">
                    <div class="text-muted small mb-1"><?= gettext('Date') ?></div>
                    <div class="fw-bold"><?= InputUtils::escapeHTML($pledge['date']) ?></div>
                </div>

                <div class="col-sm-6 col-lg-3">
                    <div class="text-muted small mb-1"><?= gettext('Fiscal Year') ?></div>
                    <div class="fw-bold"><?= InputUtils::escapeHTML($fyLabel) ?></div>
                </div>

                <?php if (!$isPledge): ?>
                <div class="col-sm-6 col-lg-3">
                    <div class="text-muted small mb-1"><?= gettext('Payment Method') ?></div>
                    <div class="fw-bold text-break" id="pledge-method"><?= $methodLabel ?></div>
                </div>

                <?php if (!empty($pledge['checkNo'])): ?>
                <div class="col-sm-6 col-lg-3">
                    <div class="text-muted small mb-1"><?= gettext('Check #') ?></div>
                    <div class="fw-bold"><?= InputUtils::escapeHTML((string) $pledge['checkNo']) ?></div>
                </div>
                <?php endif; ?>

                <?php if ($pledge['method'] === 'TRANSFER' && ($pledge['transferReference'] ?? '') !== ''): ?>
                <div class="col-sm-6 col-lg-3">
                    <div class="text-muted small mb-1"><?= gettext('Transfer Reference') ?></div>
                    <div class="fw-bold"><?= htmlspecialchars($pledge['transferReference'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
                </div>
                <?php endif; ?>

                <?php if ($pledge['depositId']): ?>
                <div class="col-sm-6 col-lg-3">
                    <div class="text-muted small mb-1"><?= gettext('Deposit Slip') ?></div>
                    <div class="fw-bold">
                        <a href="<?= $sRootPath ?>/finance/deposit/<?= (int) $pledge['depositId'] ?>">
                            <?= sprintf(gettext('Deposit #%d'), (int) $pledge['depositId']) ?>
                        </a>
                    </div>
                </div>
                <?php endif; ?>
                <?php else: ?>

                <?php if (!empty($pledge['schedule'])): ?>
                <div class="col-sm-6 col-lg-3">
                    <div class="text-muted small mb-1"><?= gettext('Schedule') ?></div>
                    <div class="fw-bold"><?= InputUtils::escapeHTML($pledge['schedule']) ?></div>
                </div>
                <?php endif; ?>
                <?php endif; ?>

                <div class="col-sm-6 col-lg-3">
                    <div class="text-muted small mb-1"><?= $isGiftInKind ? gettext("Value (the giver's estimate)") : gettext('Total Amount') ?></div>
                    <div class="fw-bold fs-3 text-success">
                        <?= InputUtils::escapeHTML($pledge['total_formatted']) ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <?php if ($isPledge && $pledge['amountBasis'] === 'installment'): ?>
    <div class="alert alert-info">
        <strong><?= gettext('Amount per installment') ?>: <?= InputUtils::escapeHTML(CurrencyFormatter::format(array_sum(array_column($pledge['funds'], 'inputAmount')))) ?></strong>
        <div><?= InputUtils::escapeHTML(DateTimeUtils::formatDate($pledge['firstInstallment'])) ?> – <?= InputUtils::escapeHTML(DateTimeUtils::formatDate($pledge['lastInstallment'])) ?></div>
        <div><?= gettext('Reports and reminders use the full commitment shown above. The remaining balance is not an overdue installment calculation.') ?></div>
    </div>
    <?php elseif ($isPledge && $pledge['lastInstallment'] !== null): ?>
    <p><?= gettext('Pledge End') ?> <strong><?= InputUtils::escapeHTML(DateTimeUtils::formatDate($pledge['lastInstallment'])) ?></strong></p>
    <?php endif; ?>

    <!-- Fund Breakdown Card -->
    <div class="card mb-3">
        <div class="card-header">
            <h3 class="card-title">
                <i class="fa-solid fa-hand-holding-dollar me-2"></i>
                <?= gettext('Fund Allocation') ?>
            </h3>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-vcenter mb-0">
                    <thead>
                        <tr>
                            <th><?= gettext('Fund') ?></th>
                            <th class="text-end"><?= gettext('Amount') ?></th>
                            <?php if (!empty($pledge['funds']) && array_sum(array_column($pledge['funds'], 'nonDeductible')) > 0): ?>
                            <th class="text-end"><?= gettext('Non-Deductible') ?></th>
                            <?php endif; ?>
                            <th><?= gettext('Comment') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        $hasNonDeductible = !empty($pledge['funds'])
                            && array_sum(array_column($pledge['funds'], 'nonDeductible')) > 0;
                        foreach ($pledge['funds'] as $f):
                        ?>
                        <tr>
                            <td><?= InputUtils::escapeHTML($f['fundName']) ?></td>
                            <td class="text-end fw-bold"><?= InputUtils::escapeHTML($f['amount_formatted']) ?></td>
                            <?php if ($hasNonDeductible): ?>
                            <td class="text-end text-muted">
                                <?= (float) $f['nonDeductible'] > 0 ? '$' . number_format((float) $f['nonDeductible'], 2) : '—' ?>
                            </td>
                            <?php endif; ?>
                            <td class="text-muted"><?= InputUtils::escapeHTML($f['comment']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr class="fw-bold border-top">
                            <td><?= gettext('Total') ?></td>
                            <td class="text-end text-success">$<?= number_format((float) $pledge['total'], 2) ?></td>
                            <?php if ($hasNonDeductible): ?>
                            <td></td>
                            <?php endif; ?>
                            <td></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </div>

    <?php if ($history !== []): ?>
    <div class="card mb-3" id="pledge-history">
        <div class="card-header">
            <h3 class="card-title"><i class="fa-solid fa-clock-rotate-left me-2"></i><?= gettext('History') ?></h3>
        </div>
        <div class="list-group list-group-flush">
            <?php foreach ($history as $entry): ?>
            <div class="list-group-item">
                <div class="d-flex flex-wrap gap-2">
                    <span class="fw-bold"><?= InputUtils::escapeHTML($entry['label']) ?></span>
                    <span class="text-body-secondary"><?= InputUtils::escapeHTML(sprintf(gettext('%1$s by %2$s'), $entry['date'], $entry['actor'])) ?></span>
                </div>
                <?php if ($entry['lines'] !== []): ?>
                <ul class="list-unstyled small mb-0 mt-1">
                    <?php foreach ($entry['lines'] as $line): ?>
                    <li><?= htmlspecialchars($line, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></li>
                    <?php endforeach; ?>
                </ul>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- Action Buttons -->
    <div class="card mb-3">
        <div class="card-body d-flex gap-2">
            <a href="<?= InputUtils::escapeAttribute(FinancialService::viewUrl($pledge['groupKey'], $pledge['pledgeOrPayment'], true)) ?>"
               class="btn btn-primary">
                <i class="fa-solid fa-pencil me-1"></i><?= gettext('Edit') ?>
            </a>
            <a href="<?= $sRootPath ?>/finance/" class="btn btn-secondary">
                <i class="fa-solid fa-arrow-left me-1"></i><?= gettext('Back to Finance') ?>
            </a>
            <button type="button" class="btn btn-danger ms-auto" id="deletePledgeBtn"
                data-group-key="<?= InputUtils::escapeAttribute($pledge['groupKey']) ?>">
                <i class="fa-solid fa-trash me-1"></i><?= gettext('Delete') ?>
            </button>
        </div>
    </div>

</div>

<script nonce="<?= SystemURLs::getCSPNonce() ?>">window.CRM.pledgeDetail = <?= InputUtils::jsonEncodeForScript(['isPledge' => $isPledge, 'groupKey' => $pledge['groupKey'], 'csrfToken' => CSRFUtils::generateToken(), 'maxNoteLength' => PledgeWriter::MAX_PROBLEM_NOTE]) ?>;</script>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/finance-pledge-detail.min.js') ?>" nonce="<?= SystemURLs::getCSPNonce() ?>"></script>

<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
