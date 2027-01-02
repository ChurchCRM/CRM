<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$csrf = CSRFUtils::generateToken();
$categoryUrl = $expenseUrl . '/categories';
?>
<div class="container-xl">
    <?php if ($problem !== ''): ?>
        <div class="alert alert-warning" id="expense-category-problem" role="alert"><?= InputUtils::escapeHTML($problem) ?></div>
    <?php endif; ?>
    <?php if ($budgetNotice !== ''): ?>
        <div class="alert alert-success" id="expense-budget-notice" role="status"><?= InputUtils::escapeHTML($budgetNotice) ?></div>
    <?php endif; ?>
    <div class="card mb-3" id="expense-budget">
        <div class="card-header"><h2 class="card-title"><?= gettext('Yearly Budget') ?></h2></div>
        <div class="card-body">
            <form method="get" action="<?= InputUtils::escapeAttribute($categoryUrl) ?>" class="row g-2 align-items-end mb-3">
                <div class="col-auto">
                    <label class="form-label" for="budget-fyid"><?= gettext('Fiscal Year') ?></label>
                    <select class="form-select" id="budget-fyid" name="fyid">
                        <?php foreach ($fiscalYears as $year): ?>
                            <option value="<?= (int) $year['id'] ?>" <?= $year['id'] === $fyid ? 'selected' : '' ?>><?= InputUtils::escapeHTML($year['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-auto"><button type="submit" class="btn btn-outline-primary"><?= gettext('Show') ?></button></div>
            </form>
            <form method="post" action="<?= InputUtils::escapeAttribute($categoryUrl . '/budget') ?>">
                <input type="hidden" name="csrf_token" value="<?= InputUtils::escapeAttribute($csrf) ?>">
                <input type="hidden" name="fyid" value="<?= (int) $fyid ?>">
                <p class="text-secondary"><?= gettext('Leave an amount empty for no budget. An empty amount is not the same as 0.') ?></p>
                <div class="table-responsive">
                    <table class="table table-vcenter" id="expense-budget-table">
                        <thead><tr><th><?= gettext('Category') ?></th><th class="text-end"><?= gettext('Budget') ?></th></tr></thead>
                        <tbody>
                            <?php foreach ($categories as $row): ?>
                                <?php
                                $rowId = (int) $row->getId();
                                $typed = $budgetInput[$rowId] ?? null;
                                $amount = is_string($typed) ? $typed : ($budgets[$rowId] ?? '');
                                $rowError = $budgetErrors['budget-' . $rowId] ?? null;
                                ?>
                                <tr data-category="<?= $rowId ?>">
                                    <td><label for="budget-<?= $rowId ?>"><?= InputUtils::escapeHTML($row->getName()) ?></label></td>
                                    <td class="text-end">
                                        <input class="form-control text-end ms-auto w-50 <?= $rowError !== null ? 'is-invalid' : '' ?>"
                                               id="budget-<?= $rowId ?>" name="budget[<?= $rowId ?>]" inputmode="decimal"
                                               value="<?= InputUtils::escapeAttribute($amount) ?>"
                                               <?= $rowError !== null ? 'aria-invalid="true" aria-describedby="budget-error-' . $rowId . '"' : '' ?>>
                                        <?php if ($rowError !== null): ?>
                                            <div class="invalid-feedback" id="budget-error-<?= $rowId ?>"><?= InputUtils::escapeHTML($rowError) ?></div>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <button type="submit" class="btn btn-primary" id="budget-save"><?= gettext('Save Budget') ?></button>
                    <button type="submit" name="action" value="copy" class="btn btn-outline-secondary" id="budget-copy" formnovalidate><?= gettext('Copy last year') ?></button>
                </div>
                <div class="form-text mt-2"><?= gettext('Copy last year fills only the categories that have no amount for this year.') ?></div>
            </form>
        </div>
    </div>
    <div class="card mb-3">
        <div class="card-header"><h2 class="card-title"><?= gettext('Add Expense Category') ?></h2></div>
        <?php
        $category = null;
        require __DIR__ . '/category-form.php';
        ?>
    </div>
    <div class="card">
        <div class="list-group list-group-flush">
            <?php foreach ($categories as $category): ?>
                <details class="list-group-item px-0 py-0" <?= $errorId === $category->getId() ? 'open' : '' ?>>
                    <summary class="p-3">
                        <span class="fw-semibold"><?= InputUtils::escapeHTML($category->getName()) ?></span>
                        <?php if (!$category->getActive()): ?>
                            <span class="badge bg-secondary-lt text-secondary ms-2"><?= gettext('Inactive') ?></span>
                        <?php endif; ?>
                        <?php if ($category->getDonationFund() !== null): ?>
                            <span class="text-secondary ms-2"><?= InputUtils::escapeHTML($category->getDonationFund()->getName()) ?></span>
                        <?php endif; ?>
                    </summary>
                    <?php require __DIR__ . '/category-form.php'; ?>
                </details>
            <?php endforeach; ?>
        </div>
    </div>
</div>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/finance-expenses.min.js') ?>"></script>
<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
