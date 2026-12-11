<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\InputUtils;

/**
 * @var string   $sRootPath
 * @var int|null $depositId The deposit number filter
 * @var array    $deposits  FinanceHistoryPresenter::presentRemovedDeposits() entries, newest deletion first
 */

require SystemURLs::getDocumentRoot() . '/Include/Header.php';
?>

<div class="container-xl">

    <form class="card mb-3" method="get" action="<?= InputUtils::escapeAttribute($sRootPath) ?>/finance/deposit/deleted">
        <div class="card-body d-flex flex-wrap align-items-end gap-2">
            <div>
                <label for="deleted-deposit-id" class="form-label"><?= gettext('Deposit ID') ?></label>
                <input type="number" min="1" class="form-control" id="deleted-deposit-id" name="depositId"
                       value="<?= $depositId === null ? '' : (int) $depositId ?>">
            </div>
            <button type="submit" class="btn btn-primary"><i class="fa-solid fa-magnifying-glass me-1"></i><?= gettext('Search') ?></button>
            <?php if ($depositId !== null): ?>
            <a class="btn btn-outline-secondary" href="<?= InputUtils::escapeAttribute($sRootPath) ?>/finance/deposit/deleted"><?= gettext('Show all') ?></a>
            <?php endif; ?>
        </div>
    </form>

    <?php if ($deposits === []): ?>
    <div class="card">
        <div class="card-body text-center text-body-secondary" id="deleted-deposits-empty">
            <?= gettext('No deleted deposits with payments were found.') ?>
        </div>
    </div>
    <?php endif; ?>

    <?php foreach ($deposits as $deposit): ?>
    <div class="card mb-3 deleted-deposit" id="deleted-deposit-<?= (int) $deposit['depositId'] ?>">
        <div class="card-header flex-wrap gap-2">
            <h3 class="card-title"><?= InputUtils::escapeHTML(sprintf(gettext('Deposit #%d'), $deposit['depositId'])) ?></h3>
            <span class="text-body-secondary"><?= gettext('Deleted') ?> <?= InputUtils::escapeHTML(sprintf(gettext('%1$s by %2$s'), $deposit['date'], $deposit['actor'])) ?></span>
            <span class="ms-auto fw-bold"><?= InputUtils::escapeHTML($deposit['total']) ?></span>
        </div>
        <div class="table-responsive">
            <table class="table table-vcenter card-table">
                <thead>
                    <tr>
                        <th><?= gettext('Given by') ?></th>
                        <th><?= gettext('Date') ?></th>
                        <th><?= gettext('Method') ?></th>
                        <th><?= gettext('Funds') ?></th>
                        <th class="text-end"><?= gettext('Total') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($deposit['payments'] as $payment): ?>
                    <tr>
                        <td><?= InputUtils::escapeHTML($payment['givenBy']) ?></td>
                        <td class="text-nowrap"><?= InputUtils::escapeHTML($payment['date']) ?></td>
                        <td><?= InputUtils::escapeHTML($payment['method']) ?></td>
                        <td>
                            <?php foreach ($payment['funds'] as $fund): ?>
                            <div><?= InputUtils::escapeHTML($fund) ?></div>
                            <?php endforeach; ?>
                        </td>
                        <td class="text-end text-nowrap"><?= InputUtils::escapeHTML($payment['total']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endforeach; ?>

</div>

<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
