<?php

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\ExpenseStatus;
use ChurchCRM\Utils\CurrencyFormatter;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$money = static fn (string $amount): string => CurrencyFormatter::formatHtml((float) $amount);
// An amount spent opens the expense list filtered to the rows it adds up.
$spentLink = static function (string $amount, array $filter = []) use ($money, $period, $sRootPath): string {
    $query = ['from' => $period['from'], 'to' => $period['to'], 'status' => ExpenseStatus::Paid->value] + $filter;

    return '<a href="' . $sRootPath . '/finance/expenses?' . InputUtils::escapeAttribute(http_build_query($query)) . '">' . $money($amount) . '</a>';
};
$exportQuery = http_build_query($period['fyid'] > 0 ? ['fyid' => $period['fyid']] : ['from' => $period['from'], 'to' => $period['to']]);
$range = sprintf(gettext('%1$s to %2$s'), DateTimeUtils::formatDate($period['from']), DateTimeUtils::formatDate($period['to']));
?>

<div class="card mb-3 d-print-none">
    <div class="card-body">
        <div class="row g-3 align-items-end">
            <form method="get" class="col-12 col-md-auto">
                <label class="form-label" for="money-fyid"><?= gettext('Fiscal Year') ?></label>
                <div class="input-group">
                    <select class="form-select" id="money-fyid" name="fyid">
                        <?php if ($period['fyid'] === 0) : ?>
                            <option value="" selected><?= gettext('Select Fiscal Year') ?></option>
                        <?php endif; ?>
                        <?php foreach ($fiscalYears as $year) : ?>
                            <option value="<?= (int) $year['id'] ?>"<?= $year['id'] === $period['fyid'] ? ' selected' : '' ?>><?= InputUtils::escapeHTML($year['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn btn-primary"><?= gettext('Show') ?></button>
                </div>
            </form>
            <form method="get" class="col-12 col-md">
                <div class="row g-2 align-items-end">
                    <div class="col-6 col-md-auto">
                        <label class="form-label" for="money-from"><?= gettext('From') ?></label>
                        <input type="date" class="form-control" id="money-from" name="from" value="<?= InputUtils::escapeAttribute($period['from']) ?>" required>
                    </div>
                    <div class="col-6 col-md-auto">
                        <label class="form-label" for="money-to"><?= gettext('To') ?></label>
                        <input type="date" class="form-control" id="money-to" name="to" value="<?= InputUtils::escapeAttribute($period['to']) ?>" required>
                    </div>
                    <div class="col-auto">
                        <button type="submit" class="btn btn-outline-primary"><?= gettext('Show Dates') ?></button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="d-none d-print-block">
    <h2><?= InputUtils::escapeHTML(SystemConfig::getValue('sChurchName')) ?></h2>
    <h3><?= gettext('Money In and Out') ?></h3>
</div>

<div class="d-flex flex-wrap gap-2 align-items-center mb-3">
    <strong id="money-period"><?= InputUtils::escapeHTML($range) ?></strong>
    <div class="ms-auto d-flex gap-2 d-print-none">
        <a class="btn btn-outline-secondary" href="<?= $sRootPath ?>/finance/reports/money-in-out/export?<?= InputUtils::escapeAttribute($exportQuery) ?>">
            <i class="fa-solid fa-file-csv me-1"></i><?= gettext('Export CSV') ?>
        </a>
        <button type="button" class="btn btn-outline-secondary" data-print>
            <i class="fa-solid fa-print me-1"></i><?= gettext('Print') ?>
        </button>
    </div>
</div>

<div class="alert alert-info" role="note">
    <strong><?= gettext('This is not a bank balance.') ?></strong>
    <?= gettext('Gifts received are payments by payment date. Gifts in kind and payments flagged as a problem are not counted. Spent is paid expenses by expense date.') ?>
</div>

<?php if ($report['budgeted']) : ?>
    <p class="text-secondary" id="money-budget-note"><?= gettext('Budget, spent and left are per category for this fiscal year. Left totals count only categories that have a budget.') ?></p>
<?php endif; ?>
<?php if ($report['funds'] === [] && $report['categories'] === []) : ?>
    <div class="card"><div class="card-body text-secondary" id="money-empty"><?= gettext('No gifts or paid expenses in these dates.') ?></div></div>
<?php else : ?>
    <div class="card mb-3">
        <div class="card-header"><h3 class="card-title"><?= gettext('By Fund') ?></h3></div>
        <div class="table-responsive">
            <table class="table table-vcenter card-table" id="money-funds">
                <thead>
                    <tr>
                        <th><?= gettext('Fund') ?></th>
                        <th class="text-end"><?= gettext('Gifts Received') ?></th>
                        <th class="text-end"><?= gettext('Spent') ?></th>
                        <th class="text-end"><?= gettext('Difference') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($report['funds'] as $fund) : ?>
                        <tr data-fund="<?= (int) $fund['id'] ?>">
                            <td><?= InputUtils::escapeHTML($fund['name']) ?></td>
                            <td class="text-end text-nowrap" data-col="received"><?= $money($fund['received']) ?></td>
                            <td class="text-end text-nowrap" data-col="spent"><?= $fund['id'] > 0 ? $spentLink($fund['spent'], ['fundId' => $fund['id']]) : $money($fund['spent']) ?></td>
                            <td class="text-end text-nowrap" data-col="difference"><?= $money($fund['difference']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr class="fw-bold">
                        <td><?= gettext('Total') ?></td>
                        <td class="text-end text-nowrap" data-col="received"><?= $money($report['totals']['received']) ?></td>
                        <td class="text-end text-nowrap" data-col="spent"><?= $spentLink($report['totals']['spent']) ?></td>
                        <td class="text-end text-nowrap" data-col="difference"><?= $money($report['totals']['difference']) ?></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><h3 class="card-title"><?= gettext('Spent by Category') ?></h3></div>
        <div class="table-responsive">
            <table class="table table-vcenter card-table" id="money-categories">
                <thead>
                    <tr>
                        <th><?= gettext('Category') ?></th>
                        <?php if ($report['budgeted']) : ?>
                            <th class="text-end"><?= gettext('Budget') ?></th>
                        <?php endif; ?>
                        <th class="text-end"><?= gettext('Spent') ?></th>
                        <?php if ($report['budgeted']) : ?>
                            <th class="text-end"><?= gettext('Left') ?></th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($report['categories'] as $category) : ?>
                        <tr data-category="<?= (int) $category['id'] ?>">
                            <td><?= InputUtils::escapeHTML($category['name']) ?></td>
                            <?php if ($report['budgeted']) : ?>
                                <td class="text-end text-nowrap" data-col="budget"><?= $category['budget'] === null ? '<span class="text-secondary">' . gettext('No budget') . '</span>' : $money($category['budget']) ?></td>
                            <?php endif; ?>
                            <td class="text-end text-nowrap" data-col="spent"><?= $spentLink($category['spent'], ['categoryId' => $category['id']]) ?></td>
                            <?php if ($report['budgeted']) : ?>
                                <td class="text-end text-nowrap" data-col="left">
                                    <?php if ($category['left'] !== null) : ?>
                                        <?= $money($category['left']) ?>
                                        <?php if ($category['over']) : ?>
                                            <span class="badge bg-red-lt text-red ms-1"><?= gettext('Over budget') ?></span>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr class="fw-bold">
                        <td><?= gettext('Total') ?></td>
                        <?php if ($report['budgeted']) : ?>
                            <td class="text-end text-nowrap" data-col="budget"><?= $money($report['budgetTotals']['budget']) ?></td>
                        <?php endif; ?>
                        <td class="text-end text-nowrap" data-col="spent"><?= $spentLink($report['totals']['spent']) ?></td>
                        <?php if ($report['budgeted']) : ?>
                            <td class="text-end text-nowrap" data-col="left"><?= $money($report['budgetTotals']['left']) ?></td>
                        <?php endif; ?>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
