<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\ExpenseStatus;
use ChurchCRM\Utils\CurrencyFormatter;
use ChurchCRM\Utils\DateTimeUtils;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';
?>
<div class="container-xl">
    <form method="get" action="<?= InputUtils::escapeAttribute($expenseUrl) ?>" class="card mb-3">
        <div class="card-body">
            <div class="row g-2 align-items-end">
                <div class="col-6 col-md-3 col-xl-2">
                    <label for="expense-from" class="form-label"><?= gettext('From Date') ?></label>
                    <input id="expense-from" name="from" type="date" class="form-control" value="<?= InputUtils::escapeAttribute($filters['from'] ?? '') ?>">
                </div>
                <div class="col-6 col-md-3 col-xl-2">
                    <label for="expense-to" class="form-label"><?= gettext('To Date') ?></label>
                    <input id="expense-to" name="to" type="date" class="form-control" value="<?= InputUtils::escapeAttribute($filters['to'] ?? '') ?>">
                </div>
                <div class="col-6 col-md-3 col-xl-2">
                    <label for="expense-filter-category" class="form-label"><?= gettext('Category') ?></label>
                    <select id="expense-filter-category" name="categoryId" class="form-select">
                        <option value=""><?= gettext('All Categories') ?></option>
                        <?php foreach ($categories as $category): ?>
                            <option value="<?= (int) $category->getId() ?>" <?= ($filters['categoryId'] ?? '') === (string) $category->getId() ? 'selected' : '' ?>>
                                <?= InputUtils::escapeHTML($category->getName()) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-3 col-xl-2">
                    <label for="expense-filter-fund" class="form-label"><?= gettext('Fund') ?></label>
                    <select id="expense-filter-fund" name="fundId" class="form-select">
                        <option value=""><?= gettext('All Funds') ?></option>
                        <?php foreach ($funds as $fund): ?>
                            <option value="<?= (int) $fund->getId() ?>" <?= ($filters['fundId'] ?? '') === (string) $fund->getId() ? 'selected' : '' ?>>
                                <?= InputUtils::escapeHTML($fund->getName()) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-5 col-md-3 col-xl-2">
                    <label for="expense-status" class="form-label"><?= gettext('Status') ?></label>
                    <select id="expense-status" name="status" class="form-select">
                        <option value=""><?= gettext('All Statuses') ?></option>
                        <?php foreach (ExpenseStatus::cases() as $status): ?>
                            <option value="<?= $status->value ?>" <?= ($filters['status'] ?? '') === $status->value ? 'selected' : '' ?>>
                                <?= $status->label() ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-7 col-md col-xl-2">
                    <label for="expense-search" class="form-label"><?= gettext('Search') ?></label>
                    <input id="expense-search" name="q" type="search" class="form-control" value="<?= InputUtils::escapeAttribute($filters['q'] ?? '') ?>">
                </div>
                <div class="col-12">
                    <label class="form-check">
                        <input id="expense-no-receipt" name="noReceipt" type="checkbox" class="form-check-input" value="1" <?= ($filters['noReceipt'] ?? '') === '1' ? 'checked' : '' ?>>
                        <span class="form-check-label"><?= gettext('No receipt') ?></span>
                    </label>
                    <button class="btn btn-primary" type="submit"><?= gettext('Apply Filters') ?></button>
                    <a class="btn btn-link" href="<?= InputUtils::escapeAttribute($expenseUrl) ?>"><?= gettext('Reset Filters') ?></a>
                </div>
            </div>
        </div>
    </form>

    <div class="card">
        <div class="card-header flex-wrap gap-2">
            <div>
                <div class="text-secondary"><?= gettext('Total Paid') ?></div>
                <div id="expense-total" class="h2 mb-0 text-nowrap"><?= CurrencyFormatter::formatHtml($total) ?></div>
            </div>
            <a class="btn btn-outline-secondary ms-auto" href="<?= InputUtils::escapeAttribute($expenseUrl . '/export?' . http_build_query($filters)) ?>">
                <i class="fa-solid fa-file-csv me-1" aria-hidden="true"></i><?= gettext('Export CSV') ?>
            </a>
        </div>
        <?php if ($expenses === []): ?>
            <p class="card-body text-secondary mb-0"><?= gettext('No expenses match these filters.') ?></p>
        <?php else: ?>
            <div class="table-responsive">
                <table id="expense-list" class="table table-vcenter card-table">
                    <thead>
                        <tr>
                            <th scope="col"><?= gettext('Payee') ?></th>
                            <th scope="col" class="d-none d-md-table-cell"><?= gettext('Date') ?></th>
                            <th scope="col" class="d-none d-lg-table-cell"><?= gettext('Category') ?></th>
                            <th scope="col" class="d-none d-lg-table-cell"><?= gettext('Fund') ?></th>
                            <th scope="col"><?= gettext('Status') ?></th>
                            <th scope="col" class="text-end"><?= gettext('Amount') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($expenses as $expense): ?>
                        <?php $status = ExpenseStatus::from($expense->getStatus()); ?>
                        <tr>
                            <td class="text-break">
                                <a href="<?= InputUtils::escapeAttribute($expenseUrl . '/' . $expense->getId()) ?>">
                                    <?= InputUtils::escapeHTML($expense->getPayee()) ?>
                                </a>
                                <div class="d-md-none text-secondary"><?= InputUtils::escapeHTML(DateTimeUtils::formatDate($expense->getDate())) ?></div>
                            </td>
                            <td class="d-none d-md-table-cell"><?= InputUtils::escapeHTML(DateTimeUtils::formatDate($expense->getDate())) ?></td>
                            <td class="d-none d-lg-table-cell"><?= InputUtils::escapeHTML($expense->getExpenseCategory()->getName()) ?></td>
                            <td class="d-none d-lg-table-cell"><?= InputUtils::escapeHTML($expense->getDonationFund()?->getName()) ?></td>
                            <td><span class="badge <?= $status === ExpenseStatus::Paid ? 'bg-success-lt text-success' : 'bg-secondary-lt text-secondary' ?>"><?= $status->label() ?></span></td>
                            <td class="text-end text-nowrap"><?= CurrencyFormatter::formatHtml($expense->getAmount()) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
