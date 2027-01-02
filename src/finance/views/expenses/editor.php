<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\ExpenseReceiptService;
use ChurchCRM\Service\ExpenseService;
use ChurchCRM\Service\ExpenseStatus;
use ChurchCRM\Utils\CSRFUtils;
use ChurchCRM\Utils\CurrencyFormatter;
use ChurchCRM\Utils\InputUtils;

require SystemURLs::getDocumentRoot() . '/Include/Header.php';

$value = static fn (string $key): string => is_scalar($data[$key] ?? null) ? (string) $data[$key] : '';
$kind = $isRequest ? 'request' : 'bill';
// Label, control, length limit, the kinds that require it, and the kinds that have it.
$both = ['bill', 'request'];
$fields = [
    'personId' => [gettext('Person'), 'person', 0, ['request'], ['request']],
    'payee' => [gettext('Payee'), 'text', 100, ['bill'], ['bill']],
    'date' => [gettext('Date'), 'date', 0, $both, $both],
    'amount' => [gettext('Amount'), 'text', 11, $both, $both],
    'categoryId' => [gettext('Category'), 'select', 0, $both, $both],
    'fundId' => [gettext('Fund'), 'select', 0, ['bill'], $both],
    'method' => [gettext('Payment Method'), 'select', 0, [], ['bill']],
    'reference' => [gettext('Reference'), 'text', 100, [], ['bill']],
    'donate' => [gettext('Payment'), 'choice', 0, [], ['request']],
    'payTo' => [gettext('How to Pay Them'), 'text', 255, [], ['request']],
    'description' => [gettext('Description'), 'textarea', 255, ['request'], $both],
];
$inReview = $isRequest && $expense?->getStatus() === ExpenseStatus::FinanceReview->value;
if ($inReview) {
    $fields = array_intersect_key($fields, ['categoryId' => 1, 'fundId' => 1]);
} elseif ($expense !== null) {
    $fields = array_filter($fields, static fn (array $field): bool => in_array($kind, $field[4], true));
    unset($fields['personId']);
}
$methods = ExpenseService::methods();
?>
<div class="container-xl">
    <?php if ($conflict !== ''): ?>
        <div class="alert alert-warning" role="alert"><?= InputUtils::escapeHTML($conflict) ?></div>
    <?php endif; ?>
    <?php if ($uploadTooLarge): ?>
        <?php require __DIR__ . '/upload-too-large.php'; ?>
    <?php endif; ?>
    <form method="post" class="card" <?= $isNew ? 'enctype="multipart/form-data"' : '' ?>>
        <div class="card-body">
            <input type="hidden" name="csrf_token" value="<?= InputUtils::escapeAttribute(CSRFUtils::generateToken()) ?>">
            <?php if ($value('version') !== ''): ?>
                <input type="hidden" name="version" value="<?= InputUtils::escapeAttribute($value('version')) ?>">
            <?php endif; ?>
            <?php if ($expense === null): ?>
                <label class="form-check form-switch mb-3">
                    <input class="form-check-input" type="checkbox" id="expense-is-request" <?= $isRequest ? 'checked' : '' ?>>
                    <span class="form-check-label"><?= gettext('This pays someone back') ?></span>
                </label>
            <?php elseif ($isRequest): ?>
                <p id="expense-requester"><?= InputUtils::escapeHTML(sprintf(gettext('Requested by %s'), $expense->getPayee())) ?></p>
                <?php if ($inReview): ?>
                    <p class="text-secondary"><?= gettext('To change anything else, send the request back first.') ?></p>
                <?php endif; ?>
            <?php endif; ?>
            <div class="row g-3">
            <?php foreach ($fields as $field => [$label, $type, $limit, $requiredFor, $kinds]): ?>
                <?php
                $required = in_array($kind, $requiredFor, true);
                $used = in_array($kind, $kinds, true);
                $control = ($required ? 'required' : '') . ($used ? '' : ' disabled')
                    . ' data-expense-required="' . implode(' ', $requiredFor) . '"';
                $fieldId = 'expense-' . $field;
                $error = $errors[$field] ?? '';
                $help = $error !== '' ? $fieldId . '-error' : ($field === 'amount' ? 'expense-amount-help' : '');
                ?>
                <div class="<?= $type === 'textarea' ? 'col-12' : 'col-12 col-md-6' ?> <?= $used ? '' : 'd-none' ?>" data-expense-kinds="<?= implode(' ', $kinds) ?>">
                    <label class="form-label <?= $required ? 'required' : '' ?>" for="<?= $fieldId ?>"><?= $label ?></label>
                    <?php if ($type === 'person'): ?>
                        <select id="<?= $fieldId ?>" name="<?= $field ?>" class="person-search <?= $error !== '' ? 'is-invalid' : '' ?>" <?= $used ? '' : 'disabled' ?>
                                data-placeholder="<?= InputUtils::escapeAttribute(gettext('Search by name')) ?>" <?= $error !== '' ? 'aria-invalid="true" aria-describedby="' . $help . '"' : '' ?>>
                            <option value=""></option>
                            <?php if ($requester !== null): ?>
                                <option value="<?= (int) $requester->getId() ?>" selected><?= InputUtils::escapeHTML($requester->getFullName()) ?></option>
                            <?php endif; ?>
                        </select>
                    <?php elseif ($type === 'select'): ?>
                        <select id="<?= $fieldId ?>" name="<?= $field ?>" class="form-select <?= $error !== '' ? 'is-invalid' : '' ?>"
                                <?= $control ?> <?= $error !== '' ? 'aria-invalid="true" aria-describedby="' . $help . '"' : '' ?>>
                            <option value=""><?= $field === 'categoryId' ? gettext('Choose an expense category') : ($field === 'fundId' ? gettext('Select a fund') : '') ?></option>
                            <?php if ($field === 'categoryId'): ?>
                                <?php foreach ($categories as $category): ?>
                                    <?php $selected = $value($field) === (string) $category->getId(); ?>
                                    <?php if ($category->getActive() || $selected): ?>
                                        <option value="<?= (int) $category->getId() ?>" data-default-fund="<?= (int) $category->getFundId() ?>" <?= $selected ? 'selected' : '' ?> <?= $category->getActive() ? '' : 'disabled' ?>>
                                            <?= InputUtils::escapeHTML($category->getName()) ?>
                                        </option>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            <?php elseif ($field === 'fundId'): ?>
                                <?php foreach ($funds as $fund): ?>
                                    <option value="<?= (int) $fund->getId() ?>" <?= $value($field) === (string) $fund->getId() ? 'selected' : '' ?>><?= InputUtils::escapeHTML($fund->getName()) ?></option>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <?php foreach ($methods as $method => $name): ?>
                                    <option value="<?= $method ?>" <?= $value($field) === $method ? 'selected' : '' ?>><?= $name ?></option>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </select>
                    <?php elseif ($type === 'choice'): ?>
                        <select id="<?= $fieldId ?>" name="<?= $field ?>" class="form-select" <?= $control ?>>
                            <option value="0" <?= $value($field) !== '1' ? 'selected' : '' ?>><?= gettext('Pay them back') ?></option>
                            <option value="1" <?= $value($field) === '1' ? 'selected' : '' ?>><?= gettext('Keep it as their donation') ?></option>
                        </select>
                    <?php elseif ($type === 'textarea'): ?>
                        <textarea rows="3" id="<?= $fieldId ?>" name="<?= $field ?>" class="form-control <?= $error !== '' ? 'is-invalid' : '' ?>"
                                  maxlength="<?= $limit ?>" <?= $control ?> <?= $error !== '' ? 'aria-invalid="true" aria-describedby="' . $help . '"' : '' ?>><?= InputUtils::escapeHTML($value($field)) ?></textarea>
                    <?php else: ?>
                        <input type="<?= $type ?>" id="<?= $fieldId ?>" name="<?= $field ?>" class="form-control <?= $error !== '' ? 'is-invalid' : '' ?>"
                               value="<?= InputUtils::escapeAttribute($value($field)) ?>" <?= $limit ? 'maxlength="' . $limit . '"' : '' ?>
                               <?= $control ?> <?= $field === 'amount' ? 'inputmode="decimal"' : '' ?>
                               <?= $error !== '' ? 'aria-invalid="true"' : '' ?> <?= $help !== '' ? 'aria-describedby="' . $help . '"' : '' ?>>
                    <?php endif; ?>
                    <?php if ($error !== ''): ?>
                        <div class="invalid-feedback" id="<?= $fieldId ?>-error"><?= InputUtils::escapeHTML($error) ?></div>
                    <?php elseif ($field === 'amount'): ?>
                        <div class="form-text" id="expense-amount-help"><?= InputUtils::escapeHTML(sprintf(gettext('Currency: %s. Use a decimal point for cents.'), CurrencyFormatter::symbol())) ?></div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            <?php if ($isNew): ?>
                <div class="col-12">
                    <?php $receiptSlots = ExpenseReceiptService::MAX_FILES; ?>
                    <?php require __DIR__ . '/receipt-input.php'; ?>
                </div>
            <?php endif; ?>
            </div>
        </div>
        <div class="card-footer d-flex gap-2">
            <button type="submit" class="btn btn-primary" <?= $conflict !== '' ? 'disabled' : '' ?>><?= $isRequest && $expense !== null && !$inReview ? gettext('Send Again') : gettext('Save') ?></button>
            <a class="btn btn-outline-secondary" href="<?= InputUtils::escapeAttribute(SystemURLs::getRootPath() . $backUrl) ?>"><?= gettext('Cancel') ?></a>
        </div>
    </form>
</div>
<script src="<?= SystemURLs::assetVersioned('/skin/v2/finance-expenses.min.js') ?>"></script>
<?php require SystemURLs::getDocumentRoot() . '/Include/Footer.php'; ?>
