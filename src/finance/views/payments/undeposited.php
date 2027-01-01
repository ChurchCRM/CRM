<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\InputUtils;

/**
 * @var string $sRootPath
 * @var string $from
 * @var string $to
 * @var bool $withImported
 * @var int|null $targetDepositId
 * @var array{payments: list<array<string, mixed>>, count: int, total: string, importedHidden: int} $listing
 * @var \Propel\Runtime\Collection\ObjectCollection $openDeposits
 */

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$depositTypes = [
    'Bank'       => gettext('Bank'),
    'CreditCard' => gettext('Credit Card'),
    'BankDraft'  => gettext('Bank Draft'),
];
$hasTickable = array_any($listing['payments'], static fn (array $payment): bool => !$payment['imported']);
$pageUrl = $sRootPath . '/finance/payment/undeposited';
$clearUrl = $targetDepositId === null ? $pageUrl : $pageUrl . '?depositId=' . $targetDepositId;
?>

<form method="get" class="card mb-3" id="undepositedFilters" action="<?= InputUtils::escapeAttribute($pageUrl) ?>">
    <?php if ($targetDepositId !== null) : ?>
        <input type="hidden" name="depositId" value="<?= $targetDepositId ?>">
    <?php endif; ?>
    <div class="card-body">
        <div class="row g-3 align-items-end">
            <div class="col-6 col-md-3">
                <label for="undepositedFrom" class="form-label"><?= gettext('From Date') ?></label>
                <input type="date" class="form-control" id="undepositedFrom" name="from" value="<?= InputUtils::escapeAttribute($from) ?>">
            </div>
            <div class="col-6 col-md-3">
                <label for="undepositedTo" class="form-label"><?= gettext('To Date') ?></label>
                <input type="date" class="form-control" id="undepositedTo" name="to" value="<?= InputUtils::escapeAttribute($to) ?>">
            </div>
            <div class="col-12 col-md-3">
                <label class="form-check form-switch mb-2">
                    <input class="form-check-input" type="checkbox" id="undepositedImported" name="imported" value="1" <?= $withImported ? 'checked' : '' ?>>
                    <span class="form-check-label"><?= gettext('Show imported history') ?></span>
                </label>
            </div>
            <div class="col-12 col-md-3 d-flex gap-2 justify-content-md-end">
                <button type="submit" class="btn btn-primary" id="undepositedApply"><i class="fa-solid fa-filter me-1"></i><?= gettext('Apply') ?></button>
                <a href="<?= InputUtils::escapeAttribute($clearUrl) ?>" class="btn btn-outline-secondary"><?= gettext('Clear') ?></a>
            </div>
        </div>
        <?php if (!$withImported && $listing['importedHidden'] > 0) : ?>
            <p class="text-body-secondary small mb-0 mt-3" id="undepositedImportedHidden">
                <i class="fa-solid fa-file-import me-1"></i><?= InputUtils::escapeHTML(sprintf(
                    ngettext(
                        'Imported giving history is hidden (%d payment). Imported payments are never on a deposit.',
                        'Imported giving history is hidden (%d payments). Imported payments are never on a deposit.',
                        $listing['importedHidden']
                    ),
                    $listing['importedHidden']
                )) ?>
            </p>
        <?php endif; ?>
    </div>
</form>

<div class="card">
    <div class="card-header d-flex flex-wrap align-items-center gap-2">
        <h3 class="card-title mb-0" id="undepositedSummary">
            <?= gettext('Payments') ?>: <span id="undepositedCount"><?= (int) $listing['count'] ?></span>
            <span class="text-body-secondary mx-1">·</span>
            <?= gettext('Total') ?>: <span id="undepositedTotal"><?= InputUtils::escapeHTML($listing['total']) ?></span>
        </h3>
        <?php if ($hasTickable) : ?>
            <div class="ms-md-auto d-flex flex-wrap align-items-center gap-2 d-none" id="undepositedBulk">
                <?php if (count($openDeposits) > 0) : ?>
                    <label for="undepositedDeposit" class="form-label mb-0"><?= gettext('Add to Deposit') ?></label>
                    <select class="form-select w-auto" id="undepositedDeposit">
                        <option value=""><?= gettext('Choose a deposit') ?></option>
                        <?php foreach ($openDeposits as $deposit) : ?>
                            <?php
                            $depositId = (int) $deposit->getId();
                            $depositDate = (string) $deposit->getDate('Y-m-d');
                            $depositType = $depositTypes[$deposit->getType()] ?? (string) $deposit->getType();
                            ?>
                            <option value="<?= $depositId ?>" data-date="<?= InputUtils::escapeAttribute($depositDate) ?>" data-type="<?= InputUtils::escapeAttribute($depositType) ?>"<?= $depositId === $targetDepositId ? ' selected' : '' ?>>
                                <?= InputUtils::escapeHTML(sprintf(gettext('Deposit #%d'), $depositId) . ' (' . $depositDate . ' - ' . $depositType . ')') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <button type="button" class="btn btn-success" id="undepositedAdd" disabled><i class="fa-solid fa-circle-plus me-1"></i><span id="undepositedAddLabel"></span></button>
                <?php else : ?>
                    <span class="text-body-secondary" id="undepositedNoOpenDeposit"><?= gettext('No deposit is open.') ?></span>
                    <a class="btn btn-outline-primary" href="<?= InputUtils::escapeAttribute($sRootPath . '/finance/deposit/search') ?>"><?= gettext('Deposits') ?></a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
    <?php if ($listing['count'] === 0) : ?>
        <div class="card-body text-body-secondary" id="undepositedEmpty"><?= gettext('Every payment in this range is on a deposit.') ?></div>
    <?php else : ?>
        <div class="table-responsive">
            <table class="table table-vcenter card-table" id="undepositedPayments">
                <thead>
                    <tr>
                        <th class="w-1 no-export">
                            <?php if ($hasTickable) : ?>
                                <input type="checkbox" class="form-check-input" id="undepositedSelectAll" aria-label="<?= InputUtils::escapeAttribute(gettext('Select All')) ?>">
                            <?php endif; ?>
                        </th>
                        <th><?= gettext('Date') ?></th>
                        <th><?= gettext('Given by') ?></th>
                        <th><?= gettext('Method') ?></th>
                        <th><?= gettext('Fund') ?></th>
                        <th class="text-end"><?= gettext('Amount') ?></th>
                        <th class="w-1 no-export"></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($listing['payments'] as $payment) : ?>
                        <tr data-group-key="<?= InputUtils::escapeAttribute($payment['groupKey']) ?>" data-cents="<?= (int) $payment['cents'] ?>"<?= $payment['imported'] ? ' data-imported' : '' ?>>
                            <td class="text-nowrap">
                                <?php if (!$payment['imported']) : ?>
                                    <input type="checkbox" class="form-check-input row-select" aria-label="<?= InputUtils::escapeAttribute(gettext('Select')) ?>">
                                <?php endif; ?>
                            </td>
                            <td class="text-nowrap" data-order="<?= InputUtils::escapeAttribute($payment['date']) ?>"><?= InputUtils::escapeHTML($payment['date']) ?></td>
                            <td>
                                <span<?= $payment['anonymous'] ? ' class="text-body-secondary"' : '' ?>><?= InputUtils::escapeHTML($payment['givenBy']) ?></span>
                                <?php if ($payment['problem']) : ?>
                                    <span class="badge bg-warning-lt text-warning ms-1" data-badge="problem" title="<?= InputUtils::escapeAttribute(gettext('Flagged as a problem.')) ?>"><?= gettext('Problem') ?></span>
                                <?php endif; ?>
                                <?php if ($payment['imported']) : ?>
                                    <span class="badge bg-secondary-lt text-secondary ms-1" data-badge="imported"><?= gettext('Imported') ?></span>
                                <?php endif; ?>
                            </td>
                            <td><?= InputUtils::escapeHTML($payment['method']) ?></td>
                            <td>
                                <?php if (count($payment['funds']) > 1) : ?>
                                    <span class="text-decoration-underline text-decoration-dotted" data-bs-toggle="tooltip" title="<?= InputUtils::escapeAttribute(implode(', ', $payment['funds'])) ?>"><?= InputUtils::escapeHTML($payment['fundLabel']) ?></span>
                                <?php else : ?>
                                    <?= InputUtils::escapeHTML($payment['fundLabel']) ?>
                                <?php endif; ?>
                            </td>
                            <td class="text-end text-nowrap" data-order="<?= (int) $payment['cents'] ?>"><?= InputUtils::escapeHTML($payment['amount']) ?></td>
                            <td><a class="btn btn-sm btn-outline-secondary" href="<?= InputUtils::escapeAttribute($payment['url']) ?>"><?= gettext('View') ?></a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<script nonce="<?= SystemURLs::getCSPNonce() ?>">window.undepositedPaymentsConfig = <?= InputUtils::jsonEncodeForScript(['csrfToken' => CSRFUtils::generateToken()]) ?>;</script>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/finance-undeposited-payments.min.js') ?>" nonce="<?= SystemURLs::getCSPNonce() ?>"></script>
<?php
require SystemURLs::getDocumentRoot() . '/Include/Footer.php';
